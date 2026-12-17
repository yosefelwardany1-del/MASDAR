<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S7 2.10 (spec §5.10): loading gates.
 *
 * - A container is for a client (`containers.client_id`). Another client's goods go in only with
 *   management's permission and the container's client's agreement, both kept with who and when
 *   (`container_permissions`, append-only).
 * - An order contract from a PI with a tax refund is loaded only once its tax-inclusive invoice is
 *   filed on it (an attachment of kind `tax_invoice`).
 * - A 40' high cube holds 68 CBM and 28 tonnes (S7), where the earlier default was 26.5 t.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('containers', function (Blueprint $table) {
            $table->foreignId('client_id')->nullable()->after('shipment_id')->constrained('parties')->restrictOnDelete();
        });

        Schema::create('container_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('container_id')->constrained()->restrictOnDelete();
            // The other client whose goods may go into the container.
            $table->foreignId('client_id')->constrained('parties')->restrictOnDelete();
            $table->string('kind', 12);
            // Who at the container's client agreed (kind client), and how.
            $table->string('contact', 120)->nullable();
            $table->date('given_on');
            $table->text('note')->nullable();
            // The manager who gave it (management), or the person who recorded the client's agreement.
            $table->foreignId('given_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['container_id', 'client_id', 'kind']);
        });
        DB::statement("ALTER TABLE container_permissions ADD CONSTRAINT container_permissions_kind_check CHECK (
            kind IN ('management', 'client') AND (kind = 'management' OR (contact IS NOT NULL AND btrim(contact) <> '')))");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION container_permissions_append_only() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'a container permission is never changed or deleted' USING ERRCODE = 'restrict_violation';
            END $$;
            CREATE TRIGGER container_permissions_append_only BEFORE UPDATE OR DELETE ON container_permissions
                FOR EACH ROW EXECUTE FUNCTION container_permissions_append_only();

            CREATE OR REPLACE FUNCTION container_loads_s7_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                owner bigint;
                line_client bigint;
                refund boolean;
                order_id bigint;
            BEGIN
                IF NEW.cartons <= 0 THEN
                    RETURN NEW;
                END IF;
                SELECT c.client_id INTO owner FROM containers c WHERE c.id = NEW.container_id;
                SELECT pi.client_id, COALESCE(pi.tax_refund, false), l.supplier_order_id INTO line_client, refund, order_id
                    FROM supplier_order_lines l
                    JOIN pi_lines pl ON pl.id = l.pi_line_id
                    JOIN proforma_invoices pi ON pi.id = pl.proforma_invoice_id
                    WHERE l.id = NEW.supplier_order_line_id;

                IF owner IS NOT NULL AND line_client IS NOT NULL AND line_client <> owner AND (
                    SELECT COUNT(DISTINCT p.kind) FROM container_permissions p
                    WHERE p.container_id = NEW.container_id AND p.client_id = line_client) < 2 THEN
                    RAISE EXCEPTION 'another client''s goods go into this container only with management''s permission and the client''s agreement'
                        USING ERRCODE = 'check_violation', CONSTRAINT = 'container_loads_other_client';
                END IF;

                IF refund AND NOT EXISTS (
                    SELECT 1 FROM attachments a
                    WHERE a.attachable_type = 'App\Models\SupplierOrder' AND a.attachable_id = order_id AND a.kind = 'tax_invoice') THEN
                    RAISE EXCEPTION 'an order with a tax refund is loaded only once its tax-inclusive invoice is filed'
                        USING ERRCODE = 'check_violation', CONSTRAINT = 'container_loads_tax_invoice';
                END IF;

                RETURN NEW;
            END $$;
            CREATE TRIGGER container_loads_s7_guard BEFORE INSERT ON container_loads
                FOR EACH ROW EXECUTE FUNCTION container_loads_s7_guard();

            -- The container's client is chosen before loading and stays once goods are in.
            CREATE OR REPLACE FUNCTION containers_client_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.client_id IS DISTINCT FROM OLD.client_id AND EXISTS (
                    SELECT 1 FROM container_loads cl WHERE cl.container_id = NEW.id
                    GROUP BY cl.supplier_order_line_id HAVING SUM(cl.cartons) > 0) THEN
                    RAISE EXCEPTION 'the client of a container with goods in it does not change'
                        USING ERRCODE = 'check_violation', CONSTRAINT = 'containers_client_fixed';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER containers_client_guard BEFORE UPDATE OF client_id ON containers
                FOR EACH ROW EXECUTE FUNCTION containers_client_guard();
        SQL);

        DB::table('lookups')->where('list', 'container_type')->where('code', '40HQ')
            ->whereRaw("(meta->>'max_kg')::numeric = 26500")
            ->update(['meta' => DB::raw("jsonb_set(meta, '{max_kg}', '28000')")]);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS containers_client_guard ON containers;
            DROP FUNCTION IF EXISTS containers_client_guard();
            DROP TRIGGER IF EXISTS container_loads_s7_guard ON container_loads;
            DROP FUNCTION IF EXISTS container_loads_s7_guard();
        SQL);
        Schema::dropIfExists('container_permissions');
        DB::unprepared('DROP FUNCTION IF EXISTS container_permissions_append_only();');
        Schema::table('containers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('client_id');
        });
    }
};
