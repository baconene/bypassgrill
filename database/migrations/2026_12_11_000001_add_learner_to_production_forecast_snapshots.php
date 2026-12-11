<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the self-correcting learner did to each saved forecast: the correction it applied (null when off),
     * the factors behind it, the setup it settled on ('off' when it did not go live) and the accuracy it reached
     * on its exam dates. With these, an export shows whether a replay re-ran and what the learner changed.
     */
    public function up(): void
    {
        Schema::table('production_forecast_snapshots', function (Blueprint $table) {
            $table->decimal('learned_factor', 5, 3)->nullable()->after('rain_factor');
            $table->string('learned_from', 120)->nullable()->after('learned_factor');
            $table->string('learner_setup', 20)->nullable()->after('learned_from');
            $table->decimal('learner_accuracy', 5, 1)->nullable()->after('learner_setup');
        });
    }

    public function down(): void
    {
        Schema::table('production_forecast_snapshots', function (Blueprint $table) {
            $table->dropColumn(['learned_factor', 'learned_from', 'learner_setup', 'learner_accuracy']);
        });
    }
};
