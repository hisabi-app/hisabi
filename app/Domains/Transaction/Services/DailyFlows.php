<?php

namespace App\Domains\Transaction\Services;

/**
 * One account's flows added up from the start, for Ledger::series(): to the end of any day from the totals per
 * day, and to any place within a day from that day's transactions.
 *
 * @internal
 */
final class DailyFlows
{
    /** @var array<int, string> */
    private array $days;

    /** @var array<int, float> the running total at the end of each of $days */
    private array $running = [];

    /**
     * @param  array<string, float>  $daily  Y-m-d => the day's flows, oldest first
     * @param  array<string, array<int, array{0: string, 1: int, 2: float}>>  $intraDay  Y-m-d => [time, id, flow]
     */
    public function __construct(
        private readonly array $daily,
        private readonly array $intraDay,
    ) {
        $this->days = array_keys($daily);
        $total = 0.0;

        foreach ($daily as $flow) {
            $total += $flow;
            $this->running[] = $total;
        }
    }

    public function total(): float
    {
        return $this->running === [] ? 0.0 : end($this->running);
    }

    /**
     * Everything up to the end of $day.
     */
    public function untilEndOf(string $day): float
    {
        $low = 0;
        $high = count($this->days) - 1;
        $found = -1;

        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);

            if ($this->days[$middle] <= $day) {
                $found = $middle;
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }

        return $found === -1 ? 0.0 : $this->running[$found];
    }

    /**
     * Everything at or before the place ($time, $id): every transaction before $time, and those at $time up to $id.
     */
    public function until(string $time, int $id): float
    {
        $day = substr($time, 0, 10);

        if ($id === PHP_INT_MAX && substr($time, 11) === '23:59:59') {
            return $this->untilEndOf($day);
        }

        $total = $this->untilEndOf($day) - ($this->daily[$day] ?? 0.0);

        foreach ($this->intraDay[$day] ?? [] as [$transactionTime, $transactionId, $flow]) {
            if ($transactionTime < $time || ($transactionTime === $time && $transactionId <= $id)) {
                $total += $flow;
            }
        }

        return $total;
    }
}
