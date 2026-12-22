<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A leg moveBrand() made from one of a brand's own transactions carries what that row was before the move
     * ({transaction_id, account_id, on, amount, direction}, the row's id, its account, raw amount and direction
     * before the move, and the account the move put it on): so unlink() can give it back exactly as it was,
     * instead of reshaping it against its old brand's category like any other leg.
     */
    public function up(): void
    {
        Schema::table('transfers', function (Blueprint $table) {
            $table->json('moved_from')->nullable()->after('in_brand_id');
        });
    }

    public function down(): void
    {
        Schema::table('transfers', function (Blueprint $table) {
            $table->dropColumn('moved_from');
        });
    }
};
