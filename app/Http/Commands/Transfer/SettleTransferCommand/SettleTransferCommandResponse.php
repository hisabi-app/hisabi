<?php

namespace App\Http\Commands\Transfer\SettleTransferCommand;

use App\Domains\Transaction\Models\Transaction;
use App\Http\Resources\TransactionResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

readonly class SettleTransferCommandResponse
{
    /**
     * @param  Collection<int, Transaction>  $transactions  both legs (out first), the one-sided leg, or the standard transaction
     */
    public function __construct(
        private Collection $transactions
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'transactions' => TransactionResource::loaded($this->transactions),
        ]);
    }
}
