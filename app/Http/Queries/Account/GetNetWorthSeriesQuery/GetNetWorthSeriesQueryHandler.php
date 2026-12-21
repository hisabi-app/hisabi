<?php

namespace App\Http\Queries\Account\GetNetWorthSeriesQuery;

use App\Domains\Account\Services\AccountService;

class GetNetWorthSeriesQueryHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(GetNetWorthSeriesQuery $query): GetNetWorthSeriesQueryResponse
    {
        return new GetNetWorthSeriesQueryResponse($this->accountService->netWorthSeries($query->period));
    }
}
