<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Metrics\Metric;
use App\Domains\Category\Models\Category;

class ExpensesByCategoryMetric extends Metric
{
    public function calculate(): array
    {
        return $this->ledger()->byCategory(Category::EXPENSES, $this->getRawRange())
            ->map(fn (array $category) => ['label' => $category['name'], 'value' => $category['total']])
            ->all();
    }
}
