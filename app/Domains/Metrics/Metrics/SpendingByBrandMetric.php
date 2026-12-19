<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Metrics\Metric;
use App\Domains\Transaction\Models\Transaction;

class SpendingByBrandMetric extends Metric
{
    protected int $categoryId;

    public function __construct(?string $from, ?string $to, int $categoryId)
    {
        parent::__construct($from, $to);
        $this->categoryId = $categoryId;
    }

    public function calculate(): array
    {
        $transactions = $this->ledger()->inCategories([$this->categoryId]);

        if ($range = $this->getDayRange()) {
            $transactions->whereBetween('transactions.created_at', $range);
        }

        return $this->ledger()->byBrand($transactions)
            ->with('brand:id,name')
            ->get()
            ->map(fn (Transaction $row) => ['label' => $row->brand?->name, 'value' => (float) $row->total])
            ->all();
    }
}
