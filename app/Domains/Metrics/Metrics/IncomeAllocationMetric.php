<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Category\Models\Category;
use App\Domains\Metrics\Metric;

/**
 * Where the income went in the range: spent, saved, invested. What's left stayed in cash.
 *
 * Saved is the money moved into savings accounts (transfers in less transfers out, in the main currency; a move
 * between two savings accounts isn't saving anything) plus what's still recorded at Savings-type categories;
 * invested the same for investment accounts and Investment-type categories. Both are Ledger::putAside().
 */
class IncomeAllocationMetric extends Metric
{
    public function calculate(): array
    {
        $range = $this->getDayRange();

        return [
            'income' => $this->ledger()->total(Category::INCOME, $range),
            'spent' => $this->ledger()->total(Category::EXPENSES, $range),
            'saved' => $this->ledger()->putAside(Category::SAVINGS, $range),
            'invested' => $this->ledger()->putAside(Category::INVESTMENT, $range),
        ];
    }
}
