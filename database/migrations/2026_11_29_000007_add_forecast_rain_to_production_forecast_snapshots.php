<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Service hours the weather forecast expected rain in, and the rain-all-evening factor applied (null when none),
     * so live results show whether the rain adjustment helps.
     */
    public function up(): void
    {
        Schema::table('production_forecast_snapshots', function (Blueprint $table) {
            $table->unsignedTinyInteger('forecast_rainy_hours')->nullable()->after('rain_chance');
            $table->decimal('rain_factor', 5, 3)->nullable()->after('forecast_rainy_hours');
        });
    }

    public function down(): void
    {
        Schema::table('production_forecast_snapshots', function (Blueprint $table) {
            $table->dropColumn(['forecast_rainy_hours', 'rain_factor']);
        });
    }
};
