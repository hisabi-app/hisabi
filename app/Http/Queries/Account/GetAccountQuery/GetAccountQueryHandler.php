<?php

namespace App\Http\Queries\Account\GetAccountQuery;

use App\Domains\Account\Services\AccountService;

class GetAccountQueryHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(GetAccountQuery $query): GetAccountQueryResponse
    {
        $account = $this->accountService->find($query->id);

        return new GetAccountQueryResponse(
            $account,
            $this->accountService->lastCheck($account),
            $this->accountService->counts($account),
        );
    }
}
