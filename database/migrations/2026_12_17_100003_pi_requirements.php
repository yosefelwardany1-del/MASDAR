<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S7 2.3–2.4 (spec §5.10): at confirmation each PI line says whether the item needs a PC, a
 * sample before or after production, a design, and packing photos and shipping marks; it starts
 * from the item and is changed in the draft. A PI the client approves is marked when it has an
 * export tax refund; the mark is set until the PI is confirmed, then never changes.
 *
 * A missing or expired PC, or a design, is asked for from a certificate agent or a designer: a
 * supplier marked as one (Q-T1: outside companies), or a member of staff. A request is open
 * until it is done or cancelled, then never changes; one open request per item, factory and
 * kind. A party's language for messages (slice 2) is set on its form.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pi_lines', function (Blueprint $table) {
            $table->boolean('needs_pc')->default(false);
            $table->boolean('sample_before')->default(false);
            $table->boolean('sample_after')->default(false);
            $table->boolean('needs_design')->default(false);
            $table->boolean('needs_marks')->default(false);
        });
        Schema::table('proforma_invoices', function (Blueprint $table) {
            $table->boolean('tax_refund')->default(false);
        });
        Schema::table('parties', function (Blueprint $table) {
            $table->boolean('is_certificate_agent')->default(false);
            $table->boolean('is_designer')->default(false);
        });

        Schema::create('service_requests', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->foreignId('product_id')->constrained('products');
            $table->foreignId('supplier_id')->nullable()->constrained('parties');
            $table->foreignId('proforma_invoice_id')->nullable()->constrained('proforma_invoices');
            $table->foreignId('pi_line_id')->nullable()->constrained('pi_lines')->nullOnDelete();
            $table->foreignId('party_id')->nullable()->constrained('parties');
            $table->foreignId('assigned_to')->nullable()->constrained('users');
            $table->text('note')->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestampTz('created_at')->useCurrent();
            $table->string('outcome', 20)->nullable();
            $table->text('outcome_note')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->index(['product_id', 'closed_at']);
            $table->index(['proforma_invoice_id']);
        });
        DB::statement("ALTER TABLE service_requests ADD CONSTRAINT service_requests_kind CHECK (kind IN ('certificate', 'design'))");
        DB::statement('ALTER TABLE service_requests ADD CONSTRAINT service_requests_to CHECK (party_id IS NOT NULL OR assigned_to IS NOT NULL)');
        DB::statement("ALTER TABLE service_requests ADD CONSTRAINT service_requests_closed CHECK ((closed_at IS NULL) = (closed_by IS NULL) AND (closed_at IS NULL) = (outcome IS NULL) AND (outcome IS NULL OR outcome IN ('done', 'cancelled')))");
        DB::statement('CREATE UNIQUE INDEX service_requests_one_open ON service_requests (kind, product_id, COALESCE(supplier_id, 0)) WHERE closed_at IS NULL');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION service_requests_guard() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'a request is never deleted; cancel it' USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.closed_at IS NOT NULL THEN
                    RAISE EXCEPTION 'a request done or cancelled never changes' USING ERRCODE = 'restrict_violation';
                END IF;
                IF (NEW.kind, NEW.product_id, NEW.supplier_id, NEW.proforma_invoice_id, NEW.party_id, NEW.assigned_to, NEW.note, NEW.created_by, NEW.created_at)
                   IS DISTINCT FROM (OLD.kind, OLD.product_id, OLD.supplier_id, OLD.proforma_invoice_id, OLD.party_id, OLD.assigned_to, OLD.note, OLD.created_by, OLD.created_at) THEN
                    RAISE EXCEPTION 'a request never changes; it is done or cancelled' USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;
            CREATE TRIGGER service_requests_guard BEFORE UPDATE OR DELETE ON service_requests
                FOR EACH ROW EXECUTE FUNCTION service_requests_guard();

            -- The tax-refund mark is set while the PI waits for the client; once confirmed, it stays.
            CREATE OR REPLACE FUNCTION proforma_invoices_tax_refund_rule() RETURNS trigger AS $$
            BEGIN
                IF NEW.tax_refund IS DISTINCT FROM OLD.tax_refund AND OLD.status NOT IN ('draft', 'issued', 'accepted') THEN
                    RAISE EXCEPTION 'the tax refund mark of a confirmed PI never changes' USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;
            CREATE TRIGGER proforma_invoices_tax_refund_rule BEFORE UPDATE ON proforma_invoices
                FOR EACH ROW EXECUTE FUNCTION proforma_invoices_tax_refund_rule();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('service_requests');
        DB::unprepared('DROP FUNCTION IF EXISTS service_requests_guard(); DROP TRIGGER IF EXISTS proforma_invoices_tax_refund_rule ON proforma_invoices; DROP FUNCTION IF EXISTS proforma_invoices_tax_refund_rule();');
        Schema::table('parties', fn (Blueprint $table) => $table->dropColumn(['is_certificate_agent', 'is_designer']));
        Schema::table('proforma_invoices', fn (Blueprint $table) => $table->dropColumn('tax_refund'));
        Schema::table('pi_lines', fn (Blueprint $table) => $table->dropColumn(['needs_pc', 'sample_before', 'sample_after', 'needs_design', 'needs_marks']));
    }
};
