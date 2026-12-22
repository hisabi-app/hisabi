<?php

namespace App\Http\Queries\Currency\GetCurrenciesQuery;

use App\Domains\Currency\Services\ExchangeRates;

class GetCurrenciesQueryHandler
{
    public function __construct(
        private readonly ExchangeRates $rates
    ) {}

    public function handle(GetCurrenciesQuery $query): GetCurrenciesQueryResponse
    {
        return new GetCurrenciesQueryResponse(ExchangeRates::main(), ExchangeRates::options(), $this->rates->typed());
    }
}
