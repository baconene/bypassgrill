<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A cache table of its own for observed store weather (see the 'weather' store in config/cache.php), so
     * clearing the app cache no longer wipes the weather history the forecast learns from. Weather already in
     * the app cache is carried over.
     */
    public function up(): void
    {
        Schema::create('weather_cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->bigInteger('expiration')->index();
        });

        if (Schema::hasTable('cache')) {
            DB::table('cache')->where('key', 'like', '%pos-weather:observed:%')->orderBy('key')
                ->chunk(200, fn ($rows) => DB::table('weather_cache')->insertOrIgnore(
                    $rows->map(fn ($row) => ['key' => $row->key, 'value' => $row->value, 'expiration' => $row->expiration])->all()
                ));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('weather_cache');
    }
};
