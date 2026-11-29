<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S5 1.7: the customer manager decides whether an order contract's goods load directly at the
 * factory or go to one of MASDAR's preset warehouses (the editable list `warehouse`, empty until
 * MASDAR names them — Q-S6). Undecided until someone says.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_orders', function (Blueprint $table) {
            $table->string('load_from', 60)->nullable();
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION supplier_orders_load_from() RETURNS trigger AS $$
            BEGIN
                IF NEW.load_from IS NOT NULL AND NEW.load_from <> 'factory'
                   AND NOT EXISTS (SELECT 1 FROM lookups WHERE list = 'warehouse' AND code = NEW.load_from) THEN
                    RAISE EXCEPTION 'goods load at the factory or from a warehouse on the list, not %', NEW.load_from USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER supplier_orders_load_from BEFORE INSERT OR UPDATE OF load_from ON supplier_orders
                FOR EACH ROW EXECUTE FUNCTION supplier_orders_load_from();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS supplier_orders_load_from() CASCADE;');
        Schema::table('supplier_orders', fn (Blueprint $table) => $table->dropColumn('load_from'));
    }
};
