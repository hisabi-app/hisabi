<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Metrics\Metric;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Support\Facades\DB;

class AverageTransactionMetric extends Metric
{
    public function calculate(): array
    {
        $query = Transaction::query()
            ->join('brands', 'brands.id', '=', 'transactions.brand_id')
            ->join('categories', 'categories.id', '=', 'brands.category_id')
            ->select("categories.name as label", DB::raw("avg(transactions.amount) as value"))
            ->groupBy("categories.name")
            ->orderBy('value', 'DESC');

        if ($this->hasDateRange()) {
            $query->whereBetween('transactions.created_at', [$this->getStartDate(), $this->getEndDate()]);
        }

        // MySQL returns an aggregate over a decimal column as a string
        return $query->get()
            ->map(fn ($row) => ['label' => $row->label, 'value' => (float) $row->value])
            ->all();
    }
}
