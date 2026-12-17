<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * S7 section 6: closed records change only with a permission and a reason. A container on board
 * (its latest status at or past on_board) keeps its number, type, seal, client and loads unless the
 * writer states the reason for the change (SET LOCAL masdar.change_reason, Workflow\ClosedRecords);
 * an order contract completed or cancelled opens again only with a reason too. The permission is
 * checked by the writer; the reason by PostgreSQL, so no path changes a closed record without one.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION container_is_shipped(p_container bigint) RETURNS boolean AS $$
                SELECT COALESCE((
                    SELECT l.sort >= (SELECT b.sort FROM lookups b WHERE b.list = 'container_status' AND b.code = 'on_board')
                    FROM container_events e
                    JOIN lookups l ON l.list = 'container_status' AND l.code = e.status
                    WHERE e.container_id = p_container
                    ORDER BY e.id DESC LIMIT 1), false)
            $$ LANGUAGE sql STABLE;

            CREATE OR REPLACE FUNCTION closed_change_reason() RETURNS text AS $$
                SELECT NULLIF(btrim(COALESCE(current_setting('masdar.change_reason', true), '')), '')
            $$ LANGUAGE sql STABLE;

            CREATE OR REPLACE FUNCTION containers_closed_guard() RETURNS trigger AS $$
            BEGIN
                IF (NEW.container_no, NEW.container_type, NEW.seal_no, NEW.client_id)
                        IS DISTINCT FROM (OLD.container_no, OLD.container_type, OLD.seal_no, OLD.client_id)
                   AND container_is_shipped(OLD.id) AND closed_change_reason() IS NULL THEN
                    RAISE EXCEPTION 'container % is on board: it changes only with a reason', OLD.id
                        USING ERRCODE = 'raise_exception';
                END IF;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;
            CREATE TRIGGER containers_closed_guard BEFORE UPDATE ON containers
                FOR EACH ROW EXECUTE FUNCTION containers_closed_guard();

            CREATE OR REPLACE FUNCTION container_loads_closed_guard() RETURNS trigger AS $$
            BEGIN
                IF container_is_shipped(NEW.container_id) AND closed_change_reason() IS NULL THEN
                    RAISE EXCEPTION 'container % is on board: its loads change only with a reason', NEW.container_id
                        USING ERRCODE = 'raise_exception';
                END IF;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;
            CREATE TRIGGER container_loads_closed_guard BEFORE INSERT ON container_loads
                FOR EACH ROW EXECUTE FUNCTION container_loads_closed_guard();

            CREATE OR REPLACE FUNCTION supplier_orders_reopen_guard() RETURNS trigger AS $$
            BEGIN
                IF OLD.status IN ('completed', 'cancelled') AND NEW.status = 'open' AND closed_change_reason() IS NULL THEN
                    RAISE EXCEPTION 'order contract % is %: it opens again only with a reason', OLD.number, OLD.status
                        USING ERRCODE = 'raise_exception';
                END IF;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;
            CREATE TRIGGER supplier_orders_reopen_guard BEFORE UPDATE OF status ON supplier_orders
                FOR EACH ROW EXECUTE FUNCTION supplier_orders_reopen_guard();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS supplier_orders_reopen_guard ON supplier_orders;
            DROP FUNCTION IF EXISTS supplier_orders_reopen_guard();
            DROP TRIGGER IF EXISTS container_loads_closed_guard ON container_loads;
            DROP FUNCTION IF EXISTS container_loads_closed_guard();
            DROP TRIGGER IF EXISTS containers_closed_guard ON containers;
            DROP FUNCTION IF EXISTS containers_closed_guard();
            DROP FUNCTION IF EXISTS closed_change_reason();
            DROP FUNCTION IF EXISTS container_is_shipped(bigint);
        SQL);
    }
};
