<?php

namespace App\Http\Queries\Account\GetNetWorthSeriesQuery;

use Illuminate\Http\JsonResponse;

readonly class GetNetWorthSeriesQueryResponse
{
    public function __construct(
        private array $points
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json(['points' => $this->points]);
    }
}
