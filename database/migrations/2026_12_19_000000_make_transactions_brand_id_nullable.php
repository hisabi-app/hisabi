<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Deleting a brand leaves its transactions without one instead of deleting them.
     * The index serves Needs you's count of those, and every join from transactions to brands.
     */
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('brand_id')->nullable()->change();
            $table->index('brand_id');
        });
    }

    /**
     * Refuses while any transaction has no brand: making the column required again would
     * mean deleting those transactions or making up a brand for them.
     */
    public function down(): void
    {
        $withoutBrand = DB::table('transactions')->whereNull('brand_id')->count();

        if ($withoutBrand > 0) {
            $which = $withoutBrand === 1 ? '1 transaction has' : "{$withoutBrand} transactions have";

            throw new RuntimeException("{$which} no brand. Give each one a brand before rolling this back.");
        }

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['brand_id']);
            $table->unsignedBigInteger('brand_id')->nullable(false)->change();
        });
    }
};
