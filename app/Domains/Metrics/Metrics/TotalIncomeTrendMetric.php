<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Category\Models\Category;
use App\Domains\Metrics\Metric;
use App\Domains\Transaction\Services\Ledger;

class TotalIncomeTrendMetric extends Metric
{
    public function calculate(): array
    {
        $transactions = $this->ledger()->ofType(Category::INCOME);

        if ($range = $this->getDayRange()) {
            $transactions->whereBetween('transactions.created_at', $range);
        }

        return $this->ledger()->totalsByPeriod($transactions, Ledger::MONTH)
            ->map(fn (float $total, string $month) => ['label' => $month, 'value' => $total])
            ->values()
            ->all();
    }
}
