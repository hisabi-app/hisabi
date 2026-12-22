<?php

namespace App\Http\Commands\Transfer\UpdateTransferCommand;

use App\Domains\Transaction\Models\Transaction;
use App\Http\Resources\TransactionResource;
use Illuminate\Http\JsonResponse;

readonly class UpdateTransferCommandResponse
{
    /**
     * @param  array<int, Transaction>  $legs  out first
     */
    public function __construct(
        private array $legs
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'transactions' => TransactionResource::loaded($this->legs),
        ]);
    }
}
