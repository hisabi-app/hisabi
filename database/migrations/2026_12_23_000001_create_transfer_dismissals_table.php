<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pairs the owner said aren't a transfer, so Needs you never suggests them again.
     */
    public function up(): void
    {
        Schema::create('transfer_dismissals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('out_transaction_id')->constrained('transactions')->cascadeOnDelete();
            $table->foreignId('in_transaction_id')->constrained('transactions')->cascadeOnDelete();
            $table->timestamps();

            // Its first column serves the out key, so MySQL adds an index of its own only for the in key
            $table->unique(['out_transaction_id', 'in_transaction_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transfer_dismissals');
    }
};
