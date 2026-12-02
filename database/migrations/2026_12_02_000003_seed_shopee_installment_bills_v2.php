<?php

use Database\Seeders\ShopeeBillsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Loads the Shopee installment bills (structured import) during `php artisan migrate`, so a deploy brings them in
 * with no separate seed step. The seeder does a full refresh of category "Shopee", so it's safe to re-run.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ShopeeBillsSeeder())->run();
    }

    public function down(): void
    {
        DB::table('bills')->where('category', 'Shopee')->delete();
    }
};
