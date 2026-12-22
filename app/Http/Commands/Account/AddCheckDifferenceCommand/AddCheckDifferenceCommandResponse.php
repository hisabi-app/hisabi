<?php

namespace App\Http\Commands\Account\AddCheckDifferenceCommand;

use App\Domains\Account\Models\Account;
use App\Domains\Transaction\Models\Transaction;
use App\Http\Resources\AccountResource;
use App\Http\Resources\TransactionResource;
use Illuminate\Http\JsonResponse;

readonly class AddCheckDifferenceCommandResponse
{
    public function __construct(
        private Transaction $transaction,
        private Account $account
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            // The list's own shape, so the page can show the row as it is
            'transaction' => new TransactionResource($this->transaction->load(['brand.category', 'account'])),
            'account' => new AccountResource($this->account),
        ], 201);
    }
}
