<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S5 1.6: the customer manager plans what goes into a container before loading, and exports the
 * planned list. A plan is a working draft — cartons per order line per container, changed until
 * loading — not a record of what happened: the loads stay the record. One row per line per
 * container; a line comes only from an order contract booked on the container's shipment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('container_plan_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('container_id')->constrained('containers');
            $table->foreignId('supplier_order_line_id')->constrained('supplier_order_lines');
            $table->decimal('cartons', 18, 4);
            $table->foreignId('planned_by')->constrained('users');
            $table->timestamps();
            $table->unique(['container_id', 'supplier_order_line_id']);
        });
        DB::statement('ALTER TABLE container_plan_lines ADD CONSTRAINT container_plan_lines_cartons_check CHECK (cartons > 0)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION container_plan_lines_booked() RETURNS trigger AS $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM containers c
                    JOIN shipment_orders so ON so.shipment_id = c.shipment_id
                    JOIN supplier_order_lines sol ON sol.supplier_order_id = so.supplier_order_id
                    WHERE c.id = NEW.container_id AND sol.id = NEW.supplier_order_line_id
                ) THEN
                    RAISE EXCEPTION 'a container plans only lines of orders booked on its shipment' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER container_plan_lines_booked BEFORE INSERT OR UPDATE ON container_plan_lines
                FOR EACH ROW EXECUTE FUNCTION container_plan_lines_booked();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('container_plan_lines');
        DB::unprepared('DROP FUNCTION IF EXISTS container_plan_lines_booked();');
    }
};
