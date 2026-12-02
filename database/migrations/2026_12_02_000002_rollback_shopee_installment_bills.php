<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rolls back the imported Shopee installment bills. Runs on `php artisan migrate` (next deploy), so the data is
 * removed with no Forge console step. Deletes every bill tagged category "Shopee" (its installments cascade).
 * This also neutralizes the earlier seed migration, whose seeder has been removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('bills')->where('category', 'Shopee')->delete();
    }

    public function down(): void
    {
        // One-way cleanup: the seeder was removed, so there is nothing to re-create on rollback.
    }
};
