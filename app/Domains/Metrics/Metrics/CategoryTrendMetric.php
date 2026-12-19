<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Metrics\Metric;
use App\Domains\Transaction\Services\Ledger;

class CategoryTrendMetric extends Metric
{
    protected int $categoryId;

    public function __construct(?string $from, ?string $to, int $categoryId)
    {
        parent::__construct($from, $to);
        $this->categoryId = $categoryId;
    }

    public function calculate(): array
    {
        $transactions = $this->ledger()->inCategories([$this->categoryId]);

        if ($range = $this->getRawRange()) {
            $transactions->whereBetween('transactions.created_at', $range);
        }

        return $this->ledger()->totalsByPeriod($transactions, Ledger::MONTH)
            ->map(fn (float $total, string $month) => ['label' => $month, 'value' => $total])
            ->values()
            ->all();
    }
}
