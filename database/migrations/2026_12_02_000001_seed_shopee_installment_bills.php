<?php

use Database\Seeders\ShopeeBillsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Loads the Shopee installment bills as part of `php artisan migrate`, so a plain deploy brings them in with no
 * separate seed step (no need to open Forge). The seeder is idempotent, so re-running is safe.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ShopeeBillsSeeder())->run();
    }

    public function down(): void
    {
        // bill_installments are removed by the bills' cascade on delete
        DB::table('bills')->where('category', 'Shopee')->delete();
    }
};
