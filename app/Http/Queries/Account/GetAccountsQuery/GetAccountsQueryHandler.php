<?php

namespace App\Http\Queries\Account\GetAccountsQuery;

use App\Domains\Account\Services\AccountService;

class GetAccountsQueryHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(GetAccountsQuery $query): GetAccountsQueryResponse
    {
        return new GetAccountsQueryResponse($this->accountService->overview());
    }
}
