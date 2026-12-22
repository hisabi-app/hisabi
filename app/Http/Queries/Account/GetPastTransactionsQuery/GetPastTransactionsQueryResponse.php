<?php

namespace App\Http\Queries\Account\GetPastTransactionsQuery;

use Illuminate\Http\JsonResponse;

readonly class GetPastTransactionsQueryResponse
{
    public function __construct(
        private array $past
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json($this->past);
    }
}
