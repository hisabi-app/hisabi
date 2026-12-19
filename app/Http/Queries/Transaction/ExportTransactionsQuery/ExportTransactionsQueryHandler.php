<?php

namespace App\Http\Queries\Transaction\ExportTransactionsQuery;

use App\Domains\Transaction\Services\TransactionService;

class ExportTransactionsQueryHandler
{
    public function __construct(
        private readonly TransactionService $transactionService
    ) {}

    public function handle(ExportTransactionsQuery $query): ExportTransactionsQueryResponse
    {
        return new ExportTransactionsQueryResponse(
            transactions: $this->transactionService->getAllForExport(),
            currency: config('hisabi.currency')
        );
    }
}
