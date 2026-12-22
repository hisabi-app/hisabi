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
        $lastCheck = $this->accountService->lastCheck($account);

        return new GetAccountQueryResponse(
            $account,
            $lastCheck,
            $this->accountService->counts($account),
            $this->accountService->standing($account, $lastCheck),
        );
    }
}
