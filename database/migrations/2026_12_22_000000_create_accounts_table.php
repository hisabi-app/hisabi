<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            // current, savings, cash, credit_card, investment, property or loan; debt or asset comes from it, in code
            $table->string('kind', 20);
            $table->char('currency', 3);
            // Card and account numbers as SMS show them (digits, 3 to 6), each on one account only
            $table->json('numbers')->nullable();
            $table->decimal('credit_limit', 15, 3)->nullable();
            $table->unsignedTinyInteger('statement_day')->nullable();
            $table->unsignedTinyInteger('due_day')->nullable();
            $table->boolean('exclude_from_totals')->default(false);
            // Still counted in the months before it closed
            $table->date('closed_on')->nullable();
            // Order within its group
            $table->integer('position')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounts');
    }
};
