<?php

namespace App\Http\Commands\Transfer\UnlinkTransferCommand;

use App\Domains\Transaction\Models\Transaction;
use App\Http\Resources\TransactionResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

readonly class UnlinkTransferCommandResponse
{
    /**
     * @param  Collection<int, Transaction>  $transactions  standard again, out first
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
