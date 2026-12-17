<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S7 section 6: the exceptions report shows orders stuck in a stage — a PI issued and not confirmed,
 * or confirmed with nothing ordered from a factory, for longer than this many days. MASDAR's
 * document names no number: 14 is the starting value, changed on Lists & options (spec §12).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('stuck_days')->default(14);
        });
        DB::statement('ALTER TABLE business_settings ADD CONSTRAINT business_settings_stuck_days CHECK (stuck_days BETWEEN 1 AND 365)');
    }

    public function down(): void
    {
        Schema::table('business_settings', function (Blueprint $table) {
            $table->dropColumn('stuck_days');
        });
    }
};
