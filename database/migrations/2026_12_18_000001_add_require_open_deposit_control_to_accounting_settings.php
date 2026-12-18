<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounting_settings', function (Blueprint $table) {
            // Off by default so turning it on is a deliberate choice: when on, nothing reaches the ledger without an open shift
            $table->boolean('require_open_deposit_control')->default(false)->after('period_start_day');
        });
    }

    public function down(): void
    {
        Schema::table('accounting_settings', function (Blueprint $table) {
            $table->dropColumn('require_open_deposit_control');
        });
    }
};
