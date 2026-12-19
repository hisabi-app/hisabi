<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Category\Models\Category;
use App\Domains\Metrics\Metric;

class TotalExpensesMetric extends Metric
{
    public function calculate(): array
    {
        $previousRange = $this->getPreviousRange();

        return [
            'value' => $this->ledger()->total(Category::EXPENSES, $this->getDayRange()),
            'previous' => $previousRange ? $this->ledger()->total(Category::EXPENSES, $previousRange) : 0
        ];
    }
}
