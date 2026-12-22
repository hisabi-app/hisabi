<?php

namespace App\Domains\Goal\Services;

use App\Domains\Account\Models\Account;
use App\Domains\Currency\Services\ExchangeRates;
use App\Domains\Goal\Models\Goal;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;

/**
 * Goals over categories (their all-time total) or over accounts (their balance now, in the main currency, a debt
 * negative), never both. Every goal's progress is worked out at once, in a fixed number of queries however many
 * goals there are.
 */
class GoalService
{
    // What a goal is read with: its categories, or its accounts
    private const WITH = ['categories', 'accounts'];

    public function __construct(
        private readonly Ledger $ledger,
        private readonly ExchangeRates $rates,
    ) {}

    /**
     * Every goal with its progress, the soonest due first.
     */
    public function getAll(): Collection
    {
        $goals = Goal::query()->with(self::WITH)->orderBy('due_on')->orderBy('id')->get();
        $this->addProgress($goals);

        return $goals;
    }

    /**
     * Running goals and goals reached before their day: what the home and the kiosk show, so a goal that ended
     * or was reached months ago doesn't sit ahead of the ones still running (ended goals stay on the Budgets page).
     */
    public function getCurrent(): Collection
    {
        $goals = Goal::query()->with(self::WITH)->orderBy('due_on')->orderBy('id')
            ->whereDate('due_on', '>=', Carbon::today())
            ->get();
        $this->addProgress($goals);

        return $goals;
    }

    public function find(int $id): Goal
    {
        $goal = Goal::query()->with(self::WITH)->findOrFail($id);
        $this->addProgress(new Collection([$goal]));

        return $goal;
    }

    /**
     * What the categories hold now, all time: what a new goal over them starts from.
     *
     * @param int[] $categoryIds
     */
    public function balance(array $categoryIds): float
    {
        return (float) $this->ledger->totalsByCategory($categoryIds)->sum();
    }

    /**
     * What the accounts hold now, in the main currency (a debt negative, one with no rate at all left out): what a new
     * goal over them starts from. Three queries, one more when a currency floats.
     *
     * @param int[] $accountIds
     */
    public function accountBalance(array $accountIds): float
    {
        if ($accountIds === []) {
            return 0.0;
        }

        return round($this->ledger->withBalances(Account::query()->whereKey($accountIds))->sum(fn (Account $account) => $account->balanceMain() ?? 0.0), 3);
    }

    /**
     * A goal over categories, or over accounts ($accountIds instead): never both.
     *
     * @param string $startsOn The owner's own today, as the form sends it
     * @param string $dueOn The goal's last day, which counts in full
     * @param int[] $categoryIds
     * @param int[] $accountIds
     */
    public function create(string $name, float $amount, string $startsOn, string $dueOn, array $categoryIds, array $accountIds = []): Goal
    {
        $goal = Goal::create([
            'name' => $name,
            'amount' => $amount,
            'starts_on' => $startsOn,
            'due_on' => $dueOn,
        ]);

        $accountIds === [] ? $goal->categories()->attach($categoryIds) : $goal->accounts()->attach($accountIds);

        return $this->find($goal->id);
    }

    /**
     * Changes only what's given: null leaves a field as it is. A goal keeps the day it started, so its pace still runs from there.
     * Given categories, it tracks those (and no accounts); given accounts, those (and no categories).
     *
     * @param int[]|null $categoryIds Replaces the goal's categories when given
     * @param int[]|null $accountIds Replaces the goal's accounts when given
     */
    public function update(int $id, ?string $name = null, ?float $amount = null, ?string $dueOn = null, ?array $categoryIds = null, ?array $accountIds = null): Goal
    {
        $goal = Goal::findOrFail($id);

        $goal->fill(array_filter([
            'name' => $name,
            'amount' => $amount,
            'due_on' => $dueOn,
        ], fn ($value) => $value !== null))->save();

        if ($categoryIds !== null) {
            $goal->categories()->sync($categoryIds);
            $goal->accounts()->detach();
        }

        if ($accountIds !== null) {
            $goal->accounts()->sync($accountIds);
            $goal->categories()->detach();
        }

        return $this->find($goal->id);
    }

    public function delete(int $id): Goal
    {
        $goal = Goal::findOrFail($id);
        $goal->categories()->detach();
        $goal->accounts()->detach();
        $goal->delete();

        return $goal;
    }

    /**
     * The goal, its categories' running total on every day from its start to today (or its last day, once that's
     * passed), and the latest transactions since it started. For a goal over accounts: their balance at the end of
     * each day, in the main currency, and the transactions on them since it started (transfer legs included).
     *
     * @return array{goal: Goal, running: array{from: string, totals: float[]}, transactions: \Illuminate\Support\Collection}
     */
    public function getDetail(int $id): array
    {
        $goal = $this->find($id);
        $categoryIds = $goal->categories->modelKeys();
        $from = $goal->starts_on->copy()->startOfDay();
        $to = Carbon::today()->min($goal->due_on->copy())->startOfDay();

        if ($goal->tracksAccounts()) {
            return $this->accountDetail($goal, $from, $to);
        }

        $byDay = $this->dailyTotals($categoryIds, $from, $to->copy()->addDay());
        $balance = $goal->startBalance();
        $totals = [];

        foreach ($to->lt($from) ? [] : CarbonPeriod::create($from, $to) as $day) {
            $balance += $byDay[$day->format('Y-m-d')] ?? 0;
            $totals[] = round($balance, 3);
        }

        return [
            'goal' => $goal,
            'running' => ['from' => $from->toDateString(), 'totals' => $totals],
            'transactions' => $this->ledger->inCategories($categoryIds)
                ->where('transactions.created_at', '>=', $from)
                ->with(['brand.category', 'account'])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(50)
                ->get(),
        ];
    }

    /**
     * getDetail() for a goal over accounts: their balances at the end of each day (two or three queries however many
     * days), each in the main currency at that day's rate, and their latest transactions since it started.
     *
     * @return array{goal: Goal, running: array{from: string, totals: float[]}, transactions: \Illuminate\Support\Collection}
     */
    private function accountDetail(Goal $goal, Carbon $from, Carbon $to): array
    {
        $days = $to->lt($from) ? [] : array_map(fn (Carbon $day) => $day->format('Y-m-d'), CarbonPeriod::create($from, $to)->toArray());
        $series = $days === [] ? [] : $this->ledger->series($goal->accounts, $days);
        $rate = $this->rates->lookup($goal->accounts->pluck('currency'));

        $transactions = Transaction::query()
            ->whereIn('transactions.account_id', $goal->accounts->modelKeys())
            ->where('transactions.created_at', '>=', $from)
            ->with(['brand.category', 'account'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get();
        Transaction::loadTransfers($transactions);

        return [
            'goal' => $goal,
            'running' => [
                'from' => $from->toDateString(),
                'totals' => array_map(fn (string $day, int $i) => $this->inMain($goal->accounts, $series, $i, $rate, $day), $days, array_keys($days)),
            ],
            'transactions' => $transactions,
        ];
    }

    /**
     * Works out every goal's progress in a fixed number of queries, however many goals there are: for goals over
     * categories two (each category's all-time total, and its days from the earliest start on), for goals over
     * accounts two or three (their balances at the end of each goal's first day and now, Ledger::series()) and one for
     * the rates when a currency floats.
     */
    private function addProgress(Collection $goals): void
    {
        [$overAccounts, $overCategories] = $goals->partition(fn (Goal $goal) => $goal->tracksAccounts());

        $this->addCategoryProgress($overCategories);
        $this->addAccountProgress($overAccounts);
    }

    /**
     * Goals over accounts: progress is what the accounts hold now, and the start balance what they held at the end
     * of the goal's first day, each account in the main currency at that day's rate (today's for now) and a debt
     * negative, so paying it down is progress. An account whose currency has no rate at all counts for nothing.
     */
    private function addAccountProgress(SupportCollection $goals): void
    {
        if ($goals->isEmpty()) {
            return;
        }

        $accounts = $goals->flatMap(fn (Goal $goal) => $goal->accounts)->unique('id')->values();
        $starts = $goals->map(fn (Goal $goal) => $goal->starts_on->format('Y-m-d'))->unique()->sort()->values()->all();
        // The end of each first day, then now
        $series = $this->ledger->series($accounts, [...$starts, null]);
        $rate = $this->rates->lookup($accounts->pluck('currency'));
        $index = array_flip($starts);
        $today = Carbon::today()->format('Y-m-d');

        $goals->each(function (Goal $goal) use ($series, $rate, $index, $starts, $today) {
            $start = $goal->starts_on->format('Y-m-d');

            $goal->setProgress(
                $this->inMain($goal->accounts, $series, count($starts), $rate, $today),
                $this->inMain($goal->accounts, $series, $index[$start], $rate, $start),
            );
        });
    }

    /**
     * The accounts' balances at point $i of $series, in the main currency at $day's rate (one with no rate left out).
     *
     * @param  iterable<int, Account>  $accounts
     * @param  array<int, array<int, float>>  $series
     */
    private function inMain(iterable $accounts, array $series, int $i, Closure $rate, string $day): float
    {
        $total = 0.0;

        foreach ($accounts as $account) {
            $dayRate = $rate((string) $account->currency, $day);

            if ($dayRate !== null) {
                $total += ($series[$account->id][$i] ?? 0.0) * $dayRate;
            }
        }

        return round($total, 3) + 0.0;
    }

    /**
     * Goals over categories, with two queries however many there are: each category's all-time total, and its days
     * from the earliest start on. A goal's start balance is its all-time total less what came since it started.
     */
    private function addCategoryProgress(SupportCollection $goals): void
    {
        if ($goals->isEmpty()) {
            return;
        }

        $categoryIds = $goals->flatMap(fn (Goal $goal) => $goal->categories->modelKeys())->unique()->values()->all();
        $allTime = $this->ledger->totalsByCategory($categoryIds);
        $earliest = $goals->map(fn (Goal $goal) => $goal->starts_on)->min()->copy()->startOfDay();
        // Every day from the earliest start on, future-dated rows included, so the two totals cover the same rows
        $byCategory = $categoryIds === [] ? collect() : $this->ledger->dailyByCategory($categoryIds, $earliest, Carbon::create(9999, 12, 31));

        $goals->each(function (Goal $goal) use ($allTime, $byCategory) {
            $start = $goal->starts_on->format('Y-m-d');
            $progress = 0.0;
            $since = 0.0;

            foreach ($goal->categories->modelKeys() as $categoryId) {
                $progress += $allTime[$categoryId] ?? 0;
                $since += ($byCategory[$categoryId] ?? collect())->filter(fn ($total, $day) => $day >= $start)->sum();
            }

            $goal->setProgress($progress, $progress - $since);
        });
    }

    /**
     * @return array<string, float> Y-m-d => the categories' total that day
     */
    private function dailyTotals(array $categoryIds, Carbon $from, Carbon $to): array
    {
        if ($categoryIds === []) {
            return [];
        }

        $days = [];

        foreach ($this->ledger->dailyByCategory($categoryIds, $from, $to) as $categoryDays) {
            foreach ($categoryDays as $day => $total) {
                $days[$day] = ($days[$day] ?? 0) + $total;
            }
        }

        return $days;
    }
}
