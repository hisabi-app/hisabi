<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where each transaction's money moved, and which way. Spending and income still come from the brand's
     * category; the direction is what balances read, so it's filled in for the rows already there: money in
     * for income brands, out for everything else.
     */
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            // Nullable and never cascading: without an account a transaction still counts in spending and income
            $table->unsignedBigInteger('account_id')->nullable()->after('brand_id');
            $table->string('direction', 3)->default('out')->after('amount');
            // standard, or transfer (a leg of a move between two accounts)
            $table->string('kind', 10)->default('standard')->after('direction');
            // Before the foreign key, so MySQL uses it for the key instead of adding one of its own
            $table->index(['account_id', 'created_at']);
            $table->index('kind');
            $table->foreign('account_id')->references('id')->on('accounts')->nullOnDelete();
        });

        // One statement that MySQL, MariaDB and SQLite all run: the subquery reads brands and categories, never transactions
        DB::table('transactions')
            ->whereIn('brand_id', fn ($query) => $query->select('brands.id')
                ->from('brands')
                ->join('categories', 'categories.id', '=', 'brands.category_id')
                ->where('categories.type', 'INCOME'))
            ->update(['direction' => 'in']);
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropForeign(['account_id']);
            $table->dropIndex(['account_id', 'created_at']);
            $table->dropIndex(['kind']);
            $table->dropColumn(['account_id', 'direction', 'kind']);
        });
    }
};
