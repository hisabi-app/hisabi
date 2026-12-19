<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Category\Models\Category;
use App\Domains\Metrics\Metric;

class TotalIncomeMetric extends Metric
{
    public function calculate(): array
    {
        $previousRange = $this->getPreviousRange();

        return [
            'value' => $this->ledger()->total(Category::INCOME, $this->getRawRange()),
            'previous' => $previousRange ? $this->ledger()->total(Category::INCOME, [$previousRange['start'], $previousRange['end']]) : 0
        ];
    }
}
