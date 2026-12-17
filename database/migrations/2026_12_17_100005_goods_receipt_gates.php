<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S7 2.6–2.7 (spec §5.10): an order contract's payment term — the days after receipt the factory
 * is paid in — is set by the time its goods are received.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_orders', function ($table) {
            $table->smallInteger('payment_days')->nullable();
        });
        DB::statement('ALTER TABLE supplier_orders ADD CONSTRAINT supplier_orders_payment_days_check CHECK (payment_days IS NULL OR payment_days BETWEEN 0 AND 365)');
    }

    public function down(): void
    {
        Schema::table('supplier_orders', function ($table) {
            $table->dropColumn('payment_days');
        });
    }
};
