<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forecast_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->json('values');
            $table->timestamps();
        });
        Schema::table('production_forecast_snapshots', function (Blueprint $table) {
            $table->smallInteger('calibration_pct')->default(0);
            $table->decimal('raw_rain_factor', 5, 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('production_forecast_snapshots', function (Blueprint $table) {
            $table->dropColumn(['calibration_pct', 'raw_rain_factor']);
        });
        Schema::dropIfExists('forecast_settings');
    }
};
