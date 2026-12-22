<?php

namespace App\Http\Commands\Transaction\ChangeTransactionsAccountCommand;

use App\Domains\Transaction\Services\TransactionService;
use Illuminate\Support\Facades\DB;

class ChangeTransactionsAccountCommandHandler
{
    public function __construct(
        private readonly TransactionService $transactionService
    ) {}

    public function handle(ChangeTransactionsAccountCommand $command): ChangeTransactionsAccountCommandResponse
    {
        return DB::transaction(function () use ($command) {
            $transactions = $this->transactionService->changeAccount($command->ids, $command->accountId);
            return new ChangeTransactionsAccountCommandResponse($transactions);
        });
    }
}
