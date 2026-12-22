<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What one unit of another currency was worth in the main currency (config('hisabi.currency')) on a day:
     * fetched from Frankfurter, or typed in Settings for a currency it doesn't cover.
     */
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->char('currency', 3);
            // One unit of `currency` in the main currency
            $table->decimal('rate', 20, 10);
            // fetched or typed
            $table->string('source', 10);
            $table->timestamps();

            $table->unique(['day', 'currency']);
            // The latest rate on or before a day, per currency
            $table->index(['currency', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
