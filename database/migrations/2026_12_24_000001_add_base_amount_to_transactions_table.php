<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Rows written by one UPDATE, so a big install never holds one long lock
    private const CHUNK = 5000;

    /**
     * Each transaction's amount in the main currency, which every total adds up. Every account so far is in the
     * main currency, so it's the amount itself for every row already there; the app writes it from now on.
     */
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            // Null only while its account's currency has no rate at all (ExchangeRates fills it when one arrives)
            $table->decimal('base_amount', 15, 3)->nullable()->after('amount');
        });

        $last = (int) DB::table('transactions')->max('id');

        // By id ranges, through the query builder so the rows' own updated_at stay as they are
        for ($from = 1; $from <= $last; $from += self::CHUNK) {
            DB::table('transactions')
                ->whereBetween('id', [$from, $from + self::CHUNK - 1])
                ->whereNull('base_amount')
                ->update(['base_amount' => DB::raw('amount')]);
        }
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn('base_amount');
        });
    }
};
