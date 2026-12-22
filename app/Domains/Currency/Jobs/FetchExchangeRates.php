<?php

namespace App\Domains\Currency\Jobs;

use App\Domains\Currency\Services\ExchangeRates;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * One day's rates from Frankfurter for the currencies accounts use, then the base amounts that waited for them.
 * ExchangeRates dispatches it after the response (never while a page waits); it asks once an hour per day at most
 * (a cache lock per day), and a failure is logged without amounts while the rate before it keeps being used.
 */
class FetchExchangeRates implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly string $day
    ) {}

    public function handle(ExchangeRates $rates): void
    {
        $rates->fetchOnce($this->day);
    }
}
