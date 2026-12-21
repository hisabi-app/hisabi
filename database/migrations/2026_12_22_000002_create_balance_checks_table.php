<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('balance_checks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('account_id');
            // When the balance was true: the end of the day for typed and statement checks, the transaction's moment for SMS
            $table->dateTime('at');
            // For SMS checks: the balance right after this transaction
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            // As the bank shows it: held for assets, owed for debts
            $table->decimal('balance', 15, 3);
            // typed, sms, statement or ai
            $table->string('source', 12);
            // One check per SMS
            $table->foreignId('sms_id')->nullable()->unique()->constrained('sms')->nullOnDelete();
            // The owner said the gap before it is right
            $table->timestamp('accepted_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            // Before the foreign key, so MySQL uses it for the key instead of adding one of its own
            $table->index(['account_id', 'at']);
            // A check belongs to its account
            $table->foreign('account_id')->references('id')->on('accounts')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('balance_checks');
    }
};
