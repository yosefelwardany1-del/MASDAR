<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S7 2.8 (spec §5.10): freight prices are asked of shipping agents for a client's goods (inland
 * transport and sea freight, apart), compared in the book currency with the cheapest suggested,
 * offered to the client with the day all their goods are expected in, and the client's choice
 * recorded. A request is never deleted; quotes are withdrawn with a reason, never changed; each
 * offer round is kept as it was sent; once confirmed or cancelled a request stays so (triggers).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_settings', function (Blueprint $table) {
            $table->string('freight_request_prefix', 10)->default('FRQ');
        });

        Schema::create('freight_requests', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->string('status', 10)->default('open');
            $table->foreignId('client_id')->constrained('parties');
            $table->string('container_type', 30);
            $table->unsignedSmallInteger('containers')->default(1);
            $table->string('port_of_loading', 60)->nullable();
            $table->string('port_of_discharge', 60);
            $table->date('ready_on');
            $table->decimal('cbm', 18, 4)->nullable();
            $table->decimal('kg', 18, 4)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('chosen_offer_id')->nullable();
            $table->date('confirmed_on')->nullable();
            $table->string('confirmed_contact', 200)->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestampTz('decided_at')->nullable();
            $table->foreignId('shipment_id')->nullable()->constrained('shipments');
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
            $table->index(['status', 'id']);
            $table->index('client_id');
        });
        DB::statement("ALTER TABLE freight_requests ADD CONSTRAINT freight_requests_check CHECK (
            status IN ('open', 'offered', 'confirmed', 'cancelled')
            AND containers > 0
            AND (cbm IS NULL OR cbm >= 0) AND (kg IS NULL OR kg >= 0)
            AND ((status = 'confirmed') = (chosen_offer_id IS NOT NULL AND confirmed_on IS NOT NULL AND confirmed_contact IS NOT NULL))
            AND ((status = 'cancelled') = (cancel_reason IS NOT NULL))
            AND ((status IN ('confirmed', 'cancelled')) = (decided_by IS NOT NULL AND decided_at IS NOT NULL))
            AND (shipment_id IS NULL OR status = 'confirmed'))");

        Schema::create('freight_quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('freight_request_id')->constrained('freight_requests');
            $table->foreignId('agent_id')->constrained('parties');
            $table->decimal('inland_amount', 18, 4);
            $table->char('inland_currency', 3);
            $table->decimal('sea_amount', 18, 4);
            $table->char('sea_currency', 3);
            $table->date('received_on');
            $table->date('valid_until')->nullable();
            $table->unsignedSmallInteger('transit_days')->nullable();
            $table->date('sailing_on')->nullable();
            $table->text('note')->nullable();
            $table->timestampTz('withdrawn_at')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('users');
            $table->string('withdraw_reason', 500)->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestampTz('created_at')->useCurrent();
            $table->index('freight_request_id');
        });
        DB::statement('ALTER TABLE freight_quotes ADD CONSTRAINT freight_quotes_check CHECK (
            inland_amount >= 0 AND sea_amount >= 0 AND inland_amount + sea_amount > 0
            AND (valid_until IS NULL OR valid_until >= received_on)
            AND ((withdrawn_at IS NULL) = (withdrawn_by IS NULL)) AND ((withdrawn_at IS NULL) = (withdraw_reason IS NULL)))');

        Schema::create('freight_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('freight_request_id')->constrained('freight_requests');
            $table->unsignedSmallInteger('round');
            $table->string('label', 2);
            $table->foreignId('freight_quote_id')->constrained('freight_quotes');
            $table->decimal('price', 18, 4);
            $table->char('currency', 3);
            $table->foreignId('created_by')->constrained('users');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['freight_request_id', 'round', 'label']);
            $table->unique(['freight_request_id', 'round', 'freight_quote_id']);
        });
        DB::statement('ALTER TABLE freight_offers ADD CONSTRAINT freight_offers_check CHECK (price >= 0 AND round > 0)');

        Schema::table('freight_requests', function (Blueprint $table) {
            $table->foreign('chosen_offer_id')->references('id')->on('freight_offers');
        });

        DB::unprepared(<<<'SQL'
            -- A request is never deleted and keeps its number. Once a round of offers went to the
            -- client, what was asked (client, container, ports) stays; once confirmed or cancelled,
            -- nothing changes but the shipment booked from it, set once. The chosen offer is one of
            -- the request's latest round.
            CREATE OR REPLACE FUNCTION freight_requests_guard() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'a freight request is never deleted; cancel it' USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.number IS DISTINCT FROM OLD.number THEN
                    RAISE EXCEPTION 'a freight request keeps its number' USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.status IN ('confirmed', 'cancelled') THEN
                    IF OLD.shipment_id IS NULL AND NEW.shipment_id IS NOT NULL
                       AND (to_jsonb(NEW) - 'shipment_id' - 'updated_at') = (to_jsonb(OLD) - 'shipment_id' - 'updated_at') THEN
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'a decided freight request never changes' USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.status = 'offered' AND (NEW.client_id, NEW.container_type, NEW.containers, NEW.port_of_loading, NEW.port_of_discharge)
                    IS DISTINCT FROM (OLD.client_id, OLD.container_type, OLD.containers, OLD.port_of_loading, OLD.port_of_discharge) THEN
                    RAISE EXCEPTION 'what was offered to the client stays: client, container and ports' USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.status = 'offered' AND NOT EXISTS (SELECT 1 FROM freight_offers WHERE freight_request_id = NEW.id) THEN
                    RAISE EXCEPTION 'a freight request is offered once offers were sent' USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.chosen_offer_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM freight_offers o JOIN freight_quotes q ON q.id = o.freight_quote_id
                     WHERE o.id = NEW.chosen_offer_id AND o.freight_request_id = NEW.id AND q.withdrawn_at IS NULL
                       AND o.round = (SELECT MAX(round) FROM freight_offers WHERE freight_request_id = NEW.id)) THEN
                    RAISE EXCEPTION 'the client chooses one of the latest offers sent, of a quote not withdrawn' USING ERRCODE = 'check_violation';
                END IF;
                IF NOT EXISTS (SELECT 1 FROM parties WHERE id = NEW.client_id AND is_client) THEN
                    RAISE EXCEPTION 'a freight request is for a client' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER freight_requests_guard BEFORE UPDATE OR DELETE ON freight_requests
                FOR EACH ROW EXECUTE FUNCTION freight_requests_guard();

            CREATE OR REPLACE FUNCTION freight_requests_client() RETURNS trigger AS $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM parties WHERE id = NEW.client_id AND is_client) THEN
                    RAISE EXCEPTION 'a freight request is for a client' USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.status <> 'open' THEN
                    RAISE EXCEPTION 'a freight request starts open' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER freight_requests_client BEFORE INSERT ON freight_requests
                FOR EACH ROW EXECUTE FUNCTION freight_requests_client();

            -- Quotes come from shipping agents to an undecided request and are never changed or
            -- deleted: a wrong one is withdrawn, once, with a reason.
            CREATE OR REPLACE FUNCTION freight_quotes_guard() RETURNS trigger AS $$
            DECLARE
                r_status text;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'a freight quote is never deleted; withdraw it' USING ERRCODE = 'restrict_violation';
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF OLD.withdrawn_at IS NULL AND NEW.withdrawn_at IS NOT NULL
                       AND (to_jsonb(NEW) - 'withdrawn_at' - 'withdrawn_by' - 'withdraw_reason')
                         = (to_jsonb(OLD) - 'withdrawn_at' - 'withdrawn_by' - 'withdraw_reason') THEN
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'a freight quote never changes; withdraw it and record the new one' USING ERRCODE = 'restrict_violation';
                END IF;
                SELECT status INTO r_status FROM freight_requests WHERE id = NEW.freight_request_id;
                IF r_status NOT IN ('open', 'offered') THEN
                    RAISE EXCEPTION 'a decided freight request takes no more quotes' USING ERRCODE = 'restrict_violation';
                END IF;
                IF NOT EXISTS (SELECT 1 FROM parties WHERE id = NEW.agent_id AND is_shipping) THEN
                    RAISE EXCEPTION 'a freight quote comes from a shipping agent' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER freight_quotes_guard BEFORE INSERT OR UPDATE OR DELETE ON freight_quotes
                FOR EACH ROW EXECUTE FUNCTION freight_quotes_guard();

            -- An offer round is kept as it was sent: offers of the request's own quotes, not withdrawn.
            CREATE OR REPLACE FUNCTION freight_offers_guard() RETURNS trigger AS $$
            BEGIN
                IF TG_OP <> 'INSERT' THEN
                    RAISE EXCEPTION 'an offer sent to the client never changes' USING ERRCODE = 'restrict_violation';
                END IF;
                IF NOT EXISTS (SELECT 1 FROM freight_requests WHERE id = NEW.freight_request_id AND status IN ('open', 'offered')) THEN
                    RAISE EXCEPTION 'a decided freight request takes no more offers' USING ERRCODE = 'restrict_violation';
                END IF;
                IF NOT EXISTS (SELECT 1 FROM freight_quotes WHERE id = NEW.freight_quote_id
                                AND freight_request_id = NEW.freight_request_id AND withdrawn_at IS NULL) THEN
                    RAISE EXCEPTION 'an offer is of one of the request''s own quotes, not withdrawn' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER freight_offers_guard BEFORE INSERT OR UPDATE OR DELETE ON freight_offers
                FOR EACH ROW EXECUTE FUNCTION freight_offers_guard();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS freight_requests_guard() CASCADE; DROP FUNCTION IF EXISTS freight_requests_client() CASCADE;
            DROP FUNCTION IF EXISTS freight_quotes_guard() CASCADE; DROP FUNCTION IF EXISTS freight_offers_guard() CASCADE;');
        Schema::table('freight_requests', fn (Blueprint $table) => $table->dropForeign(['chosen_offer_id']));
        Schema::dropIfExists('freight_offers');
        Schema::dropIfExists('freight_quotes');
        Schema::dropIfExists('freight_requests');
        Schema::table('business_settings', fn (Blueprint $table) => $table->dropColumn('freight_request_prefix'));
    }
};
