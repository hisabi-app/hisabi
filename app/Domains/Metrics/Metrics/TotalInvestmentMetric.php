<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Category\Models\Category;
use App\Domains\Metrics\Metric;

class TotalInvestmentMetric extends Metric
{
    public function calculate(): array
    {
        return [
            'value' => $this->ledger()->total(Category::INVESTMENT)
        ];
    }
}
