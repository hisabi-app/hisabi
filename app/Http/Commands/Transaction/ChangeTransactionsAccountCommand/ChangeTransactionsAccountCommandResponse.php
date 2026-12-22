<?php

namespace App\Http\Commands\Transaction\ChangeTransactionsAccountCommand;

use App\Http\Resources\TransactionResource;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;

readonly class ChangeTransactionsAccountCommandResponse
{
    public function __construct(
        private Collection $transactions
    ) {}

    public function toResponse(): JsonResponse
    {
        // The list's own shape, so the page can put the rows back as they are; the same key as moving them to a brand
        return response()->json([
            'transactions' => TransactionResource::collection($this->transactions),
        ]);
    }
}
