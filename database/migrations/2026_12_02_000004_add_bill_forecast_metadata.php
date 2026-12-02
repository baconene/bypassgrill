<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->string('usage', 20)->nullable();
            $table->decimal('business_percentage', 5, 2)->nullable();
            $table->string('payment_type', 20)->nullable();
            $table->boolean('is_estimated')->default(false);
            $table->date('recurrence_anchor')->nullable();
        });
        Schema::create('bill_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
        });
        foreach (['Ingredients & food supplies', 'Packaging & disposables', 'Cooking equipment', 'Furniture & fixtures', 'Cleaning & sanitation', 'Utilities & fuel', 'Rent', 'Salaries & labor', 'Marketing & decorations', 'Subscriptions & fees', 'Repairs & maintenance', 'Other', 'Uncategorized'] as $name) {
            DB::table('bill_categories')->insert(['name' => $name]);
        }
        Schema::create('bill_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained()->cascadeOnDelete();
            $table->date('due_date');
            $table->decimal('amount', 10, 2);
            $table->timestamp('paid_at');
            $table->foreignId('financial_transaction_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_payments');
        Schema::dropIfExists('bill_categories');
        Schema::table('bills', fn (Blueprint $table) => $table->dropColumn(['usage', 'business_percentage', 'payment_type', 'is_estimated', 'recurrence_anchor']));
    }
};
