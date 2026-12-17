<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S7 2.9 (spec §5.10): FOB orders loaded at factories, with the orders of factories nearby suggested
 * to fill the container. A factory's place is its latitude and longitude (both or neither);
 * warehouses carry theirs on the warehouse list. How near counts as nearby is a setting.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parties', function (Blueprint $table) {
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
        });
        DB::statement('ALTER TABLE parties ADD CONSTRAINT parties_location_check CHECK (
            (latitude IS NULL) = (longitude IS NULL)
            AND (latitude IS NULL OR latitude BETWEEN -90 AND 90)
            AND (longitude IS NULL OR longitude BETWEEN -180 AND 180))');

        Schema::table('business_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('fob_nearby_km')->default(50);
        });
        DB::statement('ALTER TABLE business_settings ADD CONSTRAINT business_settings_fob_nearby_check CHECK (fob_nearby_km BETWEEN 1 AND 2000)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE business_settings DROP CONSTRAINT IF EXISTS business_settings_fob_nearby_check');
        Schema::table('business_settings', fn (Blueprint $table) => $table->dropColumn('fob_nearby_km'));
        DB::statement('ALTER TABLE parties DROP CONSTRAINT IF EXISTS parties_location_check');
        Schema::table('parties', fn (Blueprint $table) => $table->dropColumn(['latitude', 'longitude']));
    }
};
