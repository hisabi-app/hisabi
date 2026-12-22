<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Money moving between two of the owner's accounts: two transactions (legs, kind transfer, no brand), one on
     * each account. A row with one side empty is one-sided: to or from an account the owner doesn't track.
     */
    public function up(): void
    {
        Schema::create('transfers', function (Blueprint $table) {
            $table->id();
            // Each leg belongs to one transfer. Deleting a leg leaves the transfer one-sided; the service drops a row
            // whose both sides went
            $table->foreignId('out_transaction_id')->nullable()->unique()->constrained('transactions')->nullOnDelete();
            $table->foreignId('in_transaction_id')->nullable()->unique()->constrained('transactions')->nullOnDelete();
            // The brands two ordinary transactions had before they were linked, so unlinking gives them back.
            // No foreign key, like transactions.brand_id: a brand deleted since is simply not given back
            $table->unsignedBigInteger('out_brand_id')->nullable();
            $table->unsignedBigInteger('in_brand_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transfers');
    }
};
