<?php

namespace App\Http\Commands\Transfer\LinkTransferCommand;

use App\Domains\Transaction\Models\Transaction;
use App\Http\Resources\TransactionResource;
use Illuminate\Http\JsonResponse;

readonly class LinkTransferCommandResponse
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
