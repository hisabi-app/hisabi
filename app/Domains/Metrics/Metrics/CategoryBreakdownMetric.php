<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Metrics\Metric;
use App\Domains\Category\Models\Category;

/**
 * Spending per category in the range, biggest first, with what's needed to draw each one.
 */
class CategoryBreakdownMetric extends Metric
{
    public function calculate(): array
    {
        return $this->ledger()->byCategory(Category::EXPENSES, $this->getDayRange())->all();
    }
}
