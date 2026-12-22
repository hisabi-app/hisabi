<?php

namespace App\Domains\Currency\Jobs;

use App\Domains\Currency\Services\ExchangeRates;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Every day's rates still missing from Frankfurter for the currencies accounts use, in one series call, then the
 * base amounts those days now govern (ExchangeRates::rebase()). ExchangeRates collects the days a request or job
 * finds missing and dispatches this once, after the response (never while a page waits); it asks once an hour per
 * day at most (a cache lock per day), and a failure is logged without amounts while the rate before it keeps being
 * used.
 */
class FetchExchangeRates implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public function __construct(
        /** @var array<int, string> sorted 'Y-m-d', each clamped to today, no duplicates */
        public readonly array $days
    ) {}

    public function handle(ExchangeRates $rates): void
    {
        $rates->fetchOnce($this->days);
    }
}
