<?php

namespace App\Http\Queries\Account\GetAccountSeriesQuery;

use App\Domains\Account\Services\AccountService;

class GetAccountSeriesQueryHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(GetAccountSeriesQuery $query): GetAccountSeriesQueryResponse
    {
        $account = $this->accountService->find($query->id);

        return new GetAccountSeriesQueryResponse($this->accountService->series($account, $query->period));
    }
}
