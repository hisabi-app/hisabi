<?php

namespace App\Http\Commands\Transaction\CreateTransactionCommand;

use App\Domains\Transaction\Services\TransactionService;
use Illuminate\Support\Facades\DB;

class CreateTransactionCommandHandler
{
    public function __construct(
        private readonly TransactionService $transactionService
    ) {}

    public function handle(CreateTransactionCommand $command): CreateTransactionCommandResponse
    {
        return DB::transaction(function () use ($command) {
            $transaction = $this->transactionService->create(
                amount: (float) $command->data['amount'],
                brandId: (int) $command->data['brand_id'],
                createdAt: $command->data['created_at'],
                note: $command->data['note'] ?? null,
            );
            return new CreateTransactionCommandResponse($transaction);
        });
    }
}
