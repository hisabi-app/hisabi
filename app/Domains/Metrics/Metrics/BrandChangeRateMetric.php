<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Metrics\Metric;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;

class BrandChangeRateMetric extends Metric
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

        $previous = null;

        // Each month's change from the month before, in percent; the first month has nothing to compare with
        return $this->ledger()->totalsByPeriod($transactions, Ledger::MONTH)
            ->map(function (float $total, string $month) use (&$previous) {
                $changeRate = $previous > 0 ? ($total - $previous) / $previous * 100 : 0;
                $previous = $total;

                return ['label' => "$month ($total)", 'value' => $changeRate];
            })
            ->values()
            ->all();
    }
}
