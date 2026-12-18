<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_transactions', function (Blueprint $table) {
            $table->uuid('transfer_id')->nullable();
            $table->unique(['transfer_id', 'type']);
        });
    }

    public function down(): void
    {
        if (DB::table('financial_transactions')->whereNotNull('transfer_id')->exists()) {
            throw new RuntimeException('Preserve posted internal transfers; roll forward instead.');
        }

        Schema::table('financial_transactions', function (Blueprint $table) {
            $table->dropUnique(['transfer_id', 'type']);
            $table->dropColumn('transfer_id');
        });
    }
};
