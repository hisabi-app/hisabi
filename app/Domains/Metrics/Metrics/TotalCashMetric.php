<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Metrics\Metric;

class TotalCashMetric extends Metric
{
    public function calculate(): array
    {
        return [
            'value' => $this->ledger()->cash()
        ];
    }
}
