<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Whether a product sold out with service time left on the scored date, so its sales were capped by stock. */
    public function up(): void
    {
        Schema::table('production_forecast_snapshots', function (Blueprint $table) {
            $table->boolean('sold_out')->nullable()->after('observed_condition');
        });
    }

    public function down(): void
    {
        Schema::table('production_forecast_snapshots', function (Blueprint $table) {
            $table->dropColumn('sold_out');
        });
    }
};
