<?php

namespace App\Domains\Transaction\Services;

/**
 * One account's checks and flows from a day on, for Ledger::gaps() and Ledger::dueSoon(): the last check before that
 * day (the base), the checks since, and the money in and out from the base on. A check stands after everything at its
 * moment (SMS without a time all sit at midnight, in the order they came, not the bank's), so flows are added up to
 * the end of a moment.
 *
 * @internal
 */
final class CheckWindow
{
    /** @var array<int, string> the rows' moments, oldest first */
    private array $times = [];

    /** @var array<int, float> the running total of the rows, from the start */
    private array $running = [];

    /**
     * @param  ?object  $base  the last check before $start, or null: {id, time, order, balance (shown), accepted}
     * @param  array<int, object>  $checks  the checks since $start, in the order they sit
     * @param  string  $start  the window's first moment (Y-m-d 00:00:00)
     * @param  float  $before  the flows after the base's moment up to $start; with no base, every flow before $start
     * @param  array<int, array{0: string, 1: float}>  $rows  each transaction since $start: [moment, flow], oldest first
     */
    public function __construct(
        public readonly ?object $base,
        public readonly array $checks,
        private readonly string $start,
        private readonly float $before,
        private readonly array $rows,
    ) {
        $total = 0.0;

        foreach ($rows as [$time, $flow]) {
            $total += $flow;
            $this->times[] = $time;
            $this->running[] = $total;
        }
    }

    /**
     * The flows from the base's moment (from the very start without a base) to the end of the moment $time.
     * Before the window's start only the base sits, where this is 0.
     */
    public function upTo(string $time): float
    {
        if ($time < $this->start) {
            return 0.0;
        }

        $index = $this->lastAtOrBefore($time);

        return $this->before + ($index === -1 ? 0.0 : $this->running[$index]);
    }

    /**
     * The money that came in after the end of the moment $time (payments into a card, refunds), from the window's rows.
     */
    public function moneyInAfter(string $time): float
    {
        $total = 0.0;

        foreach ($this->rows as [$rowTime, $flow]) {
            if ($rowTime > $time && $flow > 0) {
                $total += $flow;
            }
        }

        return $total;
    }

    private function lastAtOrBefore(string $time): int
    {
        $low = 0;
        $high = count($this->times) - 1;
        $found = -1;

        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);

            if ($this->times[$middle] <= $time) {
                $found = $middle;
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }

        return $found;
    }
}
