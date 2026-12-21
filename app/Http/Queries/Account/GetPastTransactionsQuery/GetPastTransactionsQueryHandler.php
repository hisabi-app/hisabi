<?php

namespace App\Http\Queries\Account\GetPastTransactionsQuery;

use App\Domains\Account\Services\AccountService;

class GetPastTransactionsQueryHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(GetPastTransactionsQuery $query): GetPastTransactionsQueryResponse
    {
        return new GetPastTransactionsQueryResponse($this->accountService->pastTransactions($query->numbers, $query->accountId));
    }
}
