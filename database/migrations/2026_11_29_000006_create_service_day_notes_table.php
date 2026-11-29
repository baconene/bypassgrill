<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** End-of-shift note: what made a service date unusual, so the forecast can leave it out of training. */
    public function up(): void
    {
        Schema::create('service_day_notes', function (Blueprint $table) {
            $table->id();
            $table->date('service_date')->unique();
            $table->json('tags');
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_day_notes');
    }
};
