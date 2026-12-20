<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goals', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            // Like transactions.amount, so a goal can be any total the categories reach
            $table->decimal('amount', 15, 3);
            // The owner's own days: the goal's first day, and its last, which counts in full
            $table->date('starts_on');
            $table->date('due_on');
            $table->timestamps();
        });

        Schema::create('goal_category', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goal_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goal_category');
        Schema::dropIfExists('goals');
    }
};
