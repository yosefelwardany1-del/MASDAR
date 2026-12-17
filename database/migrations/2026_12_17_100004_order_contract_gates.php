<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S7 2.4–2.5 (spec §5.10): an order contract is sent, and confirmed and stamped, only when each
 * item needing a SABER certificate (PC) has a valid one for the factory; a switch on Lists &
 * options makes that a warning instead (block by default). Samples asked of a factory for an
 * order are before production (the initial sample) or after it (the final sample): a sample says
 * which, and the step is done only once the samples it needs are approved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_settings', function (Blueprint $table) {
            $table->boolean('oc_pc_blocks')->default(true);
        });
        Schema::table('samples', function (Blueprint $table) {
            $table->string('stage', 10)->nullable();
            $table->index(['supplier_order_id', 'product_id', 'stage']);
        });
        DB::statement("ALTER TABLE samples ADD CONSTRAINT samples_stage CHECK (stage IS NULL OR stage IN ('before', 'after'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE samples DROP CONSTRAINT IF EXISTS samples_stage');
        Schema::table('samples', function (Blueprint $table) {
            $table->dropIndex(['supplier_order_id', 'product_id', 'stage']);
            $table->dropColumn('stage');
        });
        Schema::table('business_settings', fn (Blueprint $table) => $table->dropColumn('oc_pc_blocks'));
    }
};
