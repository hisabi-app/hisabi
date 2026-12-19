<?php

namespace App\Domains\Metrics\Metrics;

use Carbon\Carbon;
use App\Domains\Metrics\Metric;
use App\Domains\Transaction\Services\Ledger;

class CategoryDailyTrendMetric extends Metric
{
    protected int $categoryId;

    public function __construct(?string $from, ?string $to, int $categoryId)
    {
        parent::__construct($from, $to);
        $this->categoryId = $categoryId;
    }

    public function calculate(): array
    {
        if (!$this->hasDateRange()) {
            return [];
        }

        $totals = $this->ledger()->totalsByPeriod(
            $this->ledger()->inCategories([$this->categoryId])->whereBetween('transactions.created_at', $this->getDayRange()),
            Ledger::DAY
        );

        $startDate = Carbon::parse($this->getStartDate());
        $endDate = Carbon::parse($this->getEndDate());
        $currentDate = $startDate->copy();
        $results = [];

        while ($currentDate->lte($endDate)) {
            $date = $currentDate->format('Y-m-d');
            $results[] = [
                'label' => $date,
                'value' => $totals[$date] ?? 0,
            ];
            $currentDate->addDay();
        }

        return $results;
    }
}
