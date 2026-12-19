<?php

namespace App\Http\Commands\Transaction\UpdateTransactionCommand;

use App\Domains\Transaction\Services\TransactionService;
use Illuminate\Support\Facades\DB;

class UpdateTransactionCommandHandler
{
    public function __construct(
        private readonly TransactionService $transactionService
    ) {}

    public function handle(UpdateTransactionCommand $command): UpdateTransactionCommandResponse
    {
        return DB::transaction(function () use ($command) {
            $data = $command->data;

            $transaction = $this->transactionService->update(
                $command->id,
                amount: isset($data['amount']) ? (float) $data['amount'] : null,
                brandId: isset($data['brand_id']) ? (int) $data['brand_id'] : null,
                createdAt: $data['created_at'] ?? null,
                // A note sent empty clears it; one not sent stays
                note: array_key_exists('note', $data) ? ($data['note'] ?? '') : null,
            );
            return new UpdateTransactionCommandResponse($transaction);
        });
    }
}
