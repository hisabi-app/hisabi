<?php

namespace App\Http\Queries\Account\GetAccountActivityQuery;

use App\Domains\Account\Services\AccountService;

class GetAccountActivityQueryHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(GetAccountActivityQuery $query): GetAccountActivityQueryResponse
    {
        $account = $this->accountService->find($query->id);

        return new GetAccountActivityQueryResponse($this->accountService->activity($account, $query->before));
    }
}
