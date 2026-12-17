<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The 2026-11-23 meeting: a PI is the factory quote with MASDAR's margin and any other cost added.
 * A chosen factory quote goes straight onto a PI line (or, as before, a quotation line — one or the
 * other); the margin starts from a business default that stays empty until MASDAR gives one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sourcing_requests', function (Blueprint $table) {
            $table->foreignId('pi_line_id')->nullable()->constrained('pi_lines');
        });
        DB::statement('ALTER TABLE sourcing_requests ADD CONSTRAINT sourcing_requests_one_destination CHECK (quotation_line_id IS NULL OR pi_line_id IS NULL)');
        Schema::table('business_settings', function (Blueprint $table) {
            $table->decimal('default_margin_percent', 6, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('business_settings', fn (Blueprint $table) => $table->dropColumn('default_margin_percent'));
        Schema::table('sourcing_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pi_line_id');
        });
    }
};
