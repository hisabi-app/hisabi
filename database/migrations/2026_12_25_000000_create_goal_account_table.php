<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A goal can track accounts instead of categories ("50,000 in Rainy day by 31 Mar"): its progress is their
     * balance. Gone with its goal; an account is never deleted from under one: AccountService::delete() takes it off
     * its goals first (and says which), as CategoryService::delete() does for categories.
     */
    public function up(): void
    {
        Schema::create('goal_account', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goal_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goal_account');
    }
};
