<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S7 2.11–2.12 (spec §5.10): the shipment certificate (SC) of a container.
 *
 * - A container holding an item that needs a PC takes one SC for all its goods: its number and
 *   date, kept with the container. Never changed; voided once with a reason, then a new one is
 *   entered. One live SC per container.
 * - A container with such an item is not "On board" (or any status past it) before its SC is
 *   recorded: checked when the status first reaches that point, so containers already past it
 *   keep moving.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipment_certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('container_id')->constrained('containers');
            $table->string('number', 60);
            $table->date('issued_on');
            $table->foreignId('agent_id')->nullable()->constrained('parties');
            $table->text('note')->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users');
            $table->text('void_reason')->nullable();
            $table->index(['container_id']);
        });
        DB::statement("ALTER TABLE shipment_certificates ADD CONSTRAINT shipment_certificates_number CHECK (btrim(number) <> '')");
        DB::statement("ALTER TABLE shipment_certificates ADD CONSTRAINT shipment_certificates_void CHECK ((voided_at IS NULL) = (voided_by IS NULL) AND (voided_at IS NULL OR btrim(coalesce(void_reason, '')) <> ''))");
        DB::statement('CREATE UNIQUE INDEX shipment_certificates_one_live ON shipment_certificates (container_id) WHERE voided_at IS NULL');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION shipment_certificates_guard() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'a shipment certificate is never deleted; void it' USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.voided_at IS NOT NULL THEN
                    RAISE EXCEPTION 'a voided shipment certificate never changes' USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.voided_at IS NULL
                   OR (NEW.container_id, NEW.number, NEW.issued_on, NEW.agent_id, NEW.note, NEW.created_by, NEW.created_at)
                      IS DISTINCT FROM (OLD.container_id, OLD.number, OLD.issued_on, OLD.agent_id, OLD.note, OLD.created_by, OLD.created_at) THEN
                    RAISE EXCEPTION 'a shipment certificate never changes; void it and enter the new one' USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;
            CREATE TRIGGER shipment_certificates_guard BEFORE UPDATE OR DELETE ON shipment_certificates
                FOR EACH ROW EXECUTE FUNCTION shipment_certificates_guard();

            -- Whether a container holds an item that needs a PC (a PI line marked needs_pc, loaded).
            CREATE OR REPLACE FUNCTION container_needs_sc(p_container bigint) RETURNS boolean AS $$
                SELECT EXISTS (
                    SELECT 1 FROM container_loads cl
                    JOIN supplier_order_lines sol ON sol.id = cl.supplier_order_line_id
                    JOIN pi_lines pl ON pl.id = sol.pi_line_id
                    WHERE cl.container_id = p_container AND pl.needs_pc
                    GROUP BY pl.id HAVING SUM(cl.cartons) > 0)
            $$ LANGUAGE sql STABLE;

            CREATE OR REPLACE FUNCTION container_events_sc_guard() RETURNS trigger AS $$
            DECLARE
                board_sort integer;
                new_sort integer;
                last_sort integer;
            BEGIN
                SELECT sort INTO board_sort FROM lookups WHERE list = 'container_status' AND code = 'on_board';
                SELECT sort INTO new_sort FROM lookups WHERE list = 'container_status' AND code = NEW.status;
                IF board_sort IS NULL OR new_sort IS NULL OR new_sort < board_sort THEN
                    RETURN NEW;
                END IF;
                SELECT l.sort INTO last_sort FROM container_events e
                    JOIN lookups l ON l.list = 'container_status' AND l.code = e.status
                    WHERE e.container_id = NEW.container_id ORDER BY e.id DESC LIMIT 1;
                IF last_sort IS NOT NULL AND last_sort >= board_sort THEN
                    RETURN NEW;
                END IF;
                IF container_needs_sc(NEW.container_id) AND NOT EXISTS (
                    SELECT 1 FROM shipment_certificates s WHERE s.container_id = NEW.container_id AND s.voided_at IS NULL) THEN
                    RAISE EXCEPTION 'container % holds an item that needs a PC: record its SC before it is on board', NEW.container_id
                        USING ERRCODE = 'raise_exception';
                END IF;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;
            CREATE TRIGGER container_events_sc_guard BEFORE INSERT ON container_events
                FOR EACH ROW EXECUTE FUNCTION container_events_sc_guard();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS container_events_sc_guard ON container_events');
        DB::unprepared('DROP FUNCTION IF EXISTS container_events_sc_guard()');
        DB::unprepared('DROP FUNCTION IF EXISTS container_needs_sc(bigint)');
        Schema::dropIfExists('shipment_certificates');
        DB::unprepared('DROP FUNCTION IF EXISTS shipment_certificates_guard()');
    }
};
