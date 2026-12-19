<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Metrics\Metric;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Support\Facades\DB;

class BrandStatsMetric extends Metric
{
    public function calculate(): array
    {
        $query = Transaction::query();
        if ($this->hasDateRange()) {
            $query->whereBetween('transactions.created_at', [$this->getStartDate(), $this->getEndDate()]);
        }

        $mostUsedBrand = (clone $query)
            ->select('brands.id', 'brands.name', DB::raw('COUNT(transactions.id) as transaction_count'))
            ->join('brands', 'transactions.brand_id', '=', 'brands.id')
            ->groupBy('brands.id', 'brands.name')
            ->orderBy('transaction_count', 'DESC')
            ->first();

        $highestSpendingBrand = $this->topBrand(Category::EXPENSES);
        $highestIncomeBrand = $this->topBrand(Category::INCOME);

        return [
            'mostUsedBrand' => $mostUsedBrand ? [
                'name' => $mostUsedBrand->name,
                'count' => $mostUsedBrand->transaction_count
            ] : null,
            'highestSpendingBrand' => $highestSpendingBrand ? [
                'name' => $highestSpendingBrand->brand?->name,
                'amount' => (float) $highestSpendingBrand->total
            ] : null,
            'highestIncomeBrand' => $highestIncomeBrand ? [
                'name' => $highestIncomeBrand->brand?->name,
                'amount' => (float) $highestIncomeBrand->total
            ] : null,
        ];
    }

    private function topBrand(string $type): ?Transaction
    {
        $transactions = $this->ledger()->ofType($type);

        if ($range = $this->getRawRange()) {
            $transactions->whereBetween('transactions.created_at', $range);
        }

        return $this->ledger()->byBrand($transactions)->with('brand:id,name')->first();
    }
}
