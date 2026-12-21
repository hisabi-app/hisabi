<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Category\Models\Category;
use App\Domains\Metrics\Metric;
use App\Domains\Transaction\Services\Ledger;
use Carbon\Carbon;

/**
 * Net worth at the end of every day or month across the range, carrying in everything from before it.
 * The series starts at the first transaction when the range starts earlier, and stops today.
 */
class NetWorthTrendMetric extends Metric
{
    public function __construct(?string $from = null, ?string $to = null, private readonly string $by = 'month')
    {
        parent::__construct($from, $to);
    }

    public function calculate(): array
    {
        $byDay = $this->by === 'day';
        $keyFormat = $byDay ? 'Y-m-d' : 'Y-m';
        $range = $this->getDayRange();
        // Nothing dated after today counts yet
        $to = $range ? $range[1]->min(now()->endOfDay()) : now()->endOfDay();

        if ($this->ledger()->hasAccounts()) {
            return $this->fromAccounts($range, $to, $byDay, $keyFormat);
        }

        $totals = fn (string $type) => $this->ledger()->totalsByPeriod(
            $this->ledger()->ofType($type)->where('created_at', '<=', $to),
            $byDay ? Ledger::DAY : Ledger::MONTH
        );
        $income = $totals(Category::INCOME);
        $expenses = $totals(Category::EXPENSES);
        $periods = $income->keys()->merge($expenses->keys())->unique();

        if ($periods->isEmpty()) {
            return [];
        }

        $from = Carbon::parse($periods->min() . ($byDay ? '' : '-01'));
        $from = $range ? $from->max($range[0]) : $from;
        $cursor = $byDay ? $from->copy()->startOfDay() : $from->copy()->startOfMonth();
        $net = fn ($key) => ($income[$key] ?? 0) - ($expenses[$key] ?? 0);

        $first = $cursor->format($keyFormat);
        $running = $periods->filter(fn ($key) => $key < $first)->sum($net);
        $series = [];

        while ($cursor->lte($to)) {
            $key = $cursor->format($keyFormat);
            $running += $net($key);
            $series[] = ['label' => $key, 'value' => round($running, 2)];
            $byDay ? $cursor->addDay() : $cursor->addMonthNoOverflow();
        }

        return $series;
    }

    /**
     * The same from the accounts: what they held at the end of each day or month, from the first one any of them
     * has a transaction or a check; the period that holds today ends now.
     */
    private function fromAccounts(?array $range, Carbon $to, bool $byDay, string $keyFormat): array
    {
        $first = $this->ledger()->firstAccountDay('net_worth');

        if ($first === null) {
            return [];
        }

        $from = Carbon::parse($first);
        $from = $range ? $from->max($range[0]) : $from;
        $cursor = $byDay ? $from->copy()->startOfDay() : $from->copy()->startOfMonth();
        $today = now()->format('Y-m-d');
        $labels = [];
        $days = [];

        while ($cursor->lte($to)) {
            $end = ($byDay ? $cursor->copy()->endOfDay() : $cursor->copy()->endOfMonth())->min($to)->format('Y-m-d');
            $labels[] = $cursor->format($keyFormat);
            $days[] = $end >= $today ? null : $end;
            $byDay ? $cursor->addDay() : $cursor->addMonthNoOverflow();
        }

        if ($days === []) {
            return [];
        }

        $values = $this->ledger()->accountTotals('net_worth', $days);

        return array_map(fn (string $label, float $value) => ['label' => $label, 'value' => round($value, 2)], $labels, $values);
    }
}
