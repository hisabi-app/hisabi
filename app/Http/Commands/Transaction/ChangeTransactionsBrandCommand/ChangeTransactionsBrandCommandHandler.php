<?php

namespace App\Http\Commands\Transaction\ChangeTransactionsBrandCommand;

use App\Domains\Transaction\Services\TransactionService;
use Illuminate\Support\Facades\DB;

class ChangeTransactionsBrandCommandHandler
{
    public function __construct(
        private readonly TransactionService $transactionService
    ) {}

    public function handle(ChangeTransactionsBrandCommand $command): ChangeTransactionsBrandCommandResponse
    {
        return DB::transaction(function () use ($command) {
            $transactions = $this->transactionService->changeBrand($command->ids, $command->brandId);
            return new ChangeTransactionsBrandCommandResponse($transactions);
        });
    }
}
