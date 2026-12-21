<?php

namespace App\Http\Queries\Account\GetAccountSeriesQuery;

use Illuminate\Http\JsonResponse;

readonly class GetAccountSeriesQueryResponse
{
    public function __construct(
        private array $points
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json(['points' => $this->points]);
    }
}
