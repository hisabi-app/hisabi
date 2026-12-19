<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Metrics\Metric;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;

class BrandTrendMetric extends Metric
{
    protected int $brandId;

    public function __construct(?string $from, ?string $to, int $brandId)
    {
        parent::__construct($from, $to);
        $this->brandId = $brandId;
    }

    public function calculate(): array
    {
        $transactions = Transaction::query()->where('brand_id', $this->brandId);

        if ($range = $this->getDayRange()) {
            $transactions->whereBetween('transactions.created_at', $range);
        }

        return $this->ledger()->totalsByPeriod($transactions, Ledger::MONTH)
            ->map(fn (float $total, string $month) => ['label' => $month, 'value' => $total])
            ->values()
            ->all();
    }
}
