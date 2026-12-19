<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Metrics\Metric;
use App\Domains\Category\Models\Category;

class IncomeByCategoryMetric extends Metric
{
    public function calculate(): array
    {
        return $this->ledger()->byCategory(Category::INCOME, $this->getDayRange())
            ->map(fn (array $category) => ['label' => $category['name'], 'value' => $category['total']])
            ->all();
    }
}
