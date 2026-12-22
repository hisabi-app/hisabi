<?php

namespace App\Http\Commands\Currency\SetExchangeRateCommand;

use App\Domains\Currency\Services\ExchangeRates;
use Illuminate\Http\JsonResponse;

readonly class SetExchangeRateCommandResponse
{
    /**
     * @param  array{currency: string, rate: float, day: string}  $rate
     * @param  array<int, array{currency: string, rate: float, day: string}>  $typed
     */
    public function __construct(
        private array $rate,
        private array $typed
    ) {}

    public function toResponse(): JsonResponse
    {
        // The rate saved, and what GET /currencies now says
        return response()->json([
            'rate' => $this->rate,
            'main' => ExchangeRates::main(),
            'options' => ExchangeRates::options(),
            'typed' => $this->typed,
        ]);
    }
}
