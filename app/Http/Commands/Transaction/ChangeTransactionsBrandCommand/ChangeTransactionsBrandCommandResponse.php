<?php

namespace App\Http\Commands\Transaction\ChangeTransactionsBrandCommand;

use App\Http\Resources\TransactionResource;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;

readonly class ChangeTransactionsBrandCommandResponse
{
    public function __construct(
        private Collection $transactions
    ) {}

    public function toResponse(): JsonResponse
    {
        // The list's own shape, so the page can put the rows back as they are
        return response()->json([
            'transactions' => TransactionResource::collection($this->transactions),
        ]);
    }
}
