<?php

namespace App\Http\Queries\Glasses\GetGlassesWidgetQuery;

use Illuminate\Http\JsonResponse;

readonly class GetGlassesWidgetQueryResponse
{
    public function __construct(
        private string $spent,
        private string $pace,
        private string $budgetNames,
        private string $budgetStatus,
        private string $latest
    ) {}

    public function toResponse(): JsonResponse
    {
        // Flat rather than under data: the widget's manifest maps $.spent and the rest onto its text
        return response()->json([
            'spent' => $this->spent,
            'pace' => $this->pace,
            'budgetNames' => $this->budgetNames,
            'budgetStatus' => $this->budgetStatus,
            'latest' => $this->latest,
        ]);
    }
}
