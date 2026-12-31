<?php

namespace App\Http\Queries\Glasses\GetGlassesWidgetQuery;

use App\Http\Queries\Kiosk\GetKioskSummaryQuery\GetKioskSummaryQuery;
use App\Http\Queries\Kiosk\GetKioskSummaryQuery\GetKioskSummaryQueryHandler;
use Carbon\Carbon;

/**
 * The glasses' Dashboard widget: the month in a few lines of text. A widget runs no code of its own,
 * so every line comes ready to show.
 */
class GetGlassesWidgetQueryHandler
{
    public function __construct(
        private readonly GetKioskSummaryQueryHandler $getKioskSummaryQueryHandler
    ) {}

    public function handle(GetGlassesWidgetQuery $query): GetGlassesWidgetQueryResponse
    {
        // The wall kiosk's summary, which the glasses app reads too, so all three show the same figures
        $summary = $this->getKioskSummaryQueryHandler->handle(new GetKioskSummaryQuery())->toResponse()->getData(true)['data'];
        $budgets = $this->mostUrgent($summary['budgets']);

        return new GetGlassesWidgetQueryResponse(
            spent: $this->money((float) $summary['spent']) . ' spent',
            pace: $this->pace((float) $summary['spent'], (float) $summary['spent_last_month_to_date']),
            // Names and amounts sit in two text boxes side by side, the only way their columns line up
            budgetNames: $budgets ? implode("\n", array_column($budgets, 'name')) : 'No budgets yet',
            budgetStatus: implode("\n", array_map(fn (array $budget) => $this->budgetStatus($budget), $budgets)),
            latest: $summary['latest'] ? $this->latest($summary['latest']) : ''
        );
    }

    private function pace(float $spent, float $spentLastMonthToDate): string
    {
        $difference = $spent - $spentLastMonthToDate;

        if (abs($difference) < 1) {
            return 'The same as this time last month';
        }

        return $this->money(abs($difference)) . ($difference < 0 ? ' less' : ' more') . ' than this time last month';
    }

    /**
     * Over first, then ahead of the period's pace, then the fullest: three fit. A saving budget
     * reads the other way round, so it isn't one of them.
     */
    private function mostUrgent(array $budgets): array
    {
        $spending = array_values(array_filter($budgets, fn (array $budget) => ! $budget['is_saving']));
        usort($spending, fn (array $a, array $b) => $this->urgency($b) <=> $this->urgency($a));

        return array_slice($spending, 0, 3);
    }

    private function urgency(array $budget): float
    {
        $spentPercentage = (float) $budget['total_spent_percentage'];

        if ((float) $budget['remaining_to_spend'] < 0) {
            return 1000 + $spentPercentage;
        }

        if ($spentPercentage > (float) $budget['elapsed_days_percentage']) {
            return 500 + $spentPercentage;
        }

        return $spentPercentage;
    }

    private function budgetStatus(array $budget): string
    {
        $remaining = (float) $budget['remaining_to_spend'];

        return $remaining < 0 ? $this->money(-$remaining) . ' over' : $this->money($remaining) . ' left';
    }

    private function latest(array $transaction): string
    {
        $date = Carbon::parse($transaction['created_at']);
        $day = match (true) {
            $date->isToday() => 'Today',
            $date->isYesterday() => 'Yesterday',
            default => $date->format('j M'),
        };

        // In its account's own currency, as its SMS said it
        $amount = $this->money((float) $transaction['amount'], $transaction['account']['currency'] ?? null, 2);

        return "Latest: {$transaction['brand']['name']} · {$amount} · {$day}";
    }

    private function money(float $amount, ?string $currency = null, int $decimals = 0): string
    {
        return ($currency ?? config('hisabi.currency')) . ' ' . number_format($amount, $decimals);
    }
}
