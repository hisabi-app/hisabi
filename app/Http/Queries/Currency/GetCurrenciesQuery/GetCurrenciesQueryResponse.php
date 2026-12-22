<?php

namespace App\Http\Queries\Currency\GetCurrenciesQuery;

use Illuminate\Http\JsonResponse;

readonly class GetCurrenciesQueryResponse
{
    /**
     * @param  array<int, string>  $options
     * @param  array<int, array{currency: string, rate: float, day: string}>  $typed
     */
    public function __construct(
        private string $main,
        private array $options,
        private array $typed
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            // Every total, budget and chart is in it
            'main' => $this->main,
            // What an account can be in, the main currency first
            'options' => $this->options,
            // The latest rate typed in Settings for each currency that has one
            'typed' => $this->typed,
        ]);
    }
}
