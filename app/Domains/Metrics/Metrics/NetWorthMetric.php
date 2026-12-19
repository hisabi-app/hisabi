<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Metrics\Metric;

class NetWorthMetric extends Metric
{
    public function calculate(): array
    {
        $range = $this->getDayRange();
        // Nothing dated after today counts yet
        $end = $range ? $range[1]->min(now()->endOfDay()) : now()->endOfDay();
        $value = $this->ledger()->netWorth($end);

        if (! $range) {
            return ['value' => $value, 'change' => null];
        }

        // Where it stood when the range ended, and how much the range itself added or took away
        return ['value' => $value, 'change' => $this->ledger()->netChange([$range[0], $end])];
    }
}
