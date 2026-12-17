<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S7 2.12 (spec §5.10): the shipping agent's freight bill of a container, and how its invoice is
 * made.
 *
 * - container_freight_bills: the agent's cost document for one container — inland freight and sea
 *   freight, each in its own currency (USD and RMB), the document attached. Posted from the
 *   accounting queue to the agent's statement as payable (event shipping_bill, source
 *   container_freight_bill). Never changed; voided once with a reason after its entry is reversed.
 *   One live bill per container.
 * - containers.invoice_basis: the container's invoice to the client is made by the goods' selling
 *   price, or by a commission (containers.commission_rate, a percentage). What the commission is a
 *   percentage of is open (Q-T7): business_settings.commission_base, unset until MASDAR says, and a
 *   commission invoice is refused until it is set.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('container_freight_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('container_id')->constrained('containers');
            $table->foreignId('agent_id')->constrained('parties');
            $table->string('bill_no', 60)->nullable();
            $table->date('bill_date');
            $table->decimal('inland_amount', 18, 4)->nullable();
            $table->string('inland_currency', 3)->nullable();
            $table->decimal('sea_amount', 18, 4)->nullable();
            $table->string('sea_currency', 3)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users');
            $table->text('void_reason')->nullable();
            $table->index(['container_id']);
            $table->index(['agent_id']);
        });
        DB::statement('ALTER TABLE container_freight_bills ADD CONSTRAINT container_freight_bills_inland CHECK ((inland_amount IS NULL) = (inland_currency IS NULL) AND (inland_amount IS NULL OR (inland_amount > 0 AND inland_amount = ROUND(inland_amount, 2))))');
        DB::statement('ALTER TABLE container_freight_bills ADD CONSTRAINT container_freight_bills_sea CHECK ((sea_amount IS NULL) = (sea_currency IS NULL) AND (sea_amount IS NULL OR (sea_amount > 0 AND sea_amount = ROUND(sea_amount, 2))))');
        DB::statement('ALTER TABLE container_freight_bills ADD CONSTRAINT container_freight_bills_some CHECK (inland_amount IS NOT NULL OR sea_amount IS NOT NULL)');
        DB::statement("ALTER TABLE container_freight_bills ADD CONSTRAINT container_freight_bills_void CHECK ((voided_at IS NULL) = (voided_by IS NULL) AND (voided_at IS NULL OR btrim(coalesce(void_reason, '')) <> ''))");
        DB::statement('CREATE UNIQUE INDEX container_freight_bills_one_live ON container_freight_bills (container_id) WHERE voided_at IS NULL');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION container_freight_bills_guard() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'a freight bill is never deleted; void it' USING ERRCODE = 'restrict_violation';
                END IF;
                IF TG_OP = 'INSERT' THEN
                    IF NOT EXISTS (SELECT 1 FROM parties p WHERE p.id = NEW.agent_id AND p.is_shipping) THEN
                        RAISE EXCEPTION 'a freight bill comes from a shipping agent' USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF OLD.voided_at IS NOT NULL THEN
                    RAISE EXCEPTION 'a voided freight bill never changes' USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.voided_at IS NULL
                   OR (NEW.container_id, NEW.agent_id, NEW.bill_no, NEW.bill_date, NEW.inland_amount, NEW.inland_currency, NEW.sea_amount, NEW.sea_currency, NEW.note, NEW.created_by, NEW.created_at)
                      IS DISTINCT FROM (OLD.container_id, OLD.agent_id, OLD.bill_no, OLD.bill_date, OLD.inland_amount, OLD.inland_currency, OLD.sea_amount, OLD.sea_currency, OLD.note, OLD.created_by, OLD.created_at) THEN
                    RAISE EXCEPTION 'a freight bill never changes; void it and record it again' USING ERRCODE = 'restrict_violation';
                END IF;
                IF EXISTS (SELECT 1 FROM journal_entries e WHERE e.source_type = 'container_freight_bill' AND e.source_id = OLD.id AND e.reverses_entry_id IS NULL
                           AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.reverses_entry_id = e.id)) THEN
                    RAISE EXCEPTION 'reverse the freight bill''s journal entry before voiding it' USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;
            CREATE TRIGGER container_freight_bills_guard BEFORE INSERT OR UPDATE OR DELETE ON container_freight_bills
                FOR EACH ROW EXECUTE FUNCTION container_freight_bills_guard();
        SQL);

        Schema::table('containers', function (Blueprint $table) {
            $table->string('invoice_basis', 20)->default('selling_price');
            $table->decimal('commission_rate', 7, 4)->nullable();
        });
        DB::statement("ALTER TABLE containers ADD CONSTRAINT containers_invoice_basis CHECK (invoice_basis IN ('selling_price', 'commission'))");
        DB::statement("ALTER TABLE containers ADD CONSTRAINT containers_commission_rate CHECK ((invoice_basis = 'commission') = (commission_rate IS NOT NULL) AND (commission_rate IS NULL OR (commission_rate > 0 AND commission_rate <= 100)))");

        Schema::table('business_settings', function (Blueprint $table) {
            $table->string('commission_base', 10)->nullable();
        });
        DB::statement("ALTER TABLE business_settings ADD CONSTRAINT business_settings_commission_base CHECK (commission_base IS NULL OR commission_base IN ('cost', 'value'))");
    }

    public function down(): void
    {
        Schema::table('business_settings', fn (Blueprint $table) => $table->dropColumn('commission_base'));
        Schema::table('containers', fn (Blueprint $table) => $table->dropColumn(['invoice_basis', 'commission_rate']));
        Schema::dropIfExists('container_freight_bills');
        DB::unprepared('DROP FUNCTION IF EXISTS container_freight_bills_guard()');
    }
};
