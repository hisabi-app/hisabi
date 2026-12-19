<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Category\Models\Category;
use App\Domains\Metrics\Metric;

/**
 * Where the income went in the range: spent, saved, invested. What's left stayed in cash.
 */
class IncomeAllocationMetric extends Metric
{
    public function calculate(): array
    {
        $range = $this->getDayRange();

        return [
            'income' => $this->ledger()->total(Category::INCOME, $range),
            'spent' => $this->ledger()->total(Category::EXPENSES, $range),
            'saved' => $this->ledger()->total(Category::SAVINGS, $range),
            'invested' => $this->ledger()->total(Category::INVESTMENT, $range),
        ];
    }
}
