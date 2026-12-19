<?php

namespace App\Domains\Metrics;

use App\Contracts\HasPreviousRange;
use App\Domains\Transaction\Services\Ledger;
use Carbon\Carbon;

abstract class Metric
{
    protected ?string $from = null;
    protected ?string $to = null;

    public function __construct(?string $from = null, ?string $to = null)
    {
        $this->from = $from;
        $this->to = $to;
    }

    abstract public function calculate(): array;

    protected function getStartDate(): ?string
    {
        return $this->from;
    }

    protected function getEndDate(): ?string
    {
        return $this->to;
    }

    protected function hasDateRange(): bool
    {
        return $this->from !== null && $this->to !== null;
    }

    /**
     * The range as whole days: from the start of `from` to the end of `to`, so the last day counts in full.
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    protected function getDayRange(): ?array
    {
        if (! $this->hasDateRange()) {
            return null;
        }

        return [Carbon::parse($this->from)->startOfDay(), Carbon::parse($this->to)->endOfDay()];
    }

    protected function getPreviousRange(): ?array
    {
        if (!$this->hasDateRange()) {
            return null;
        }

        $from = Carbon::parse($this->from);
        $to = Carbon::parse($this->to);
        $daysDiff = $from->diffInDays($to) + 1;

        return [
            'start' => $from->copy()->subDays($daysDiff)->format('Y-m-d'),
            'end' => $from->copy()->subDay()->format('Y-m-d'),
        ];
    }

    protected function getDateFormat(string $format): string
    {
        return Ledger::dateFormat($format);
    }

    // Every total a metric shows comes from here
    protected function ledger(): Ledger
    {
        return app(Ledger::class);
    }

    /**
     * The range exactly as it was asked for, `to` included as given (a bare date reads as its first moment).
     */
    protected function getRawRange(): ?array
    {
        return $this->hasDateRange() ? [$this->getStartDate(), $this->getEndDate()] : null;
    }
}
