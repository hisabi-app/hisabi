<?php

namespace App\Http\Commands\Currency\SetExchangeRateCommand;

readonly class SetExchangeRateCommand
{
    public function __construct(
        public string $currency,
        // One unit of the currency in the main one, today
        public float $rate
    ) {}
}
