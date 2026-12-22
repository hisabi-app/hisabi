<?php

namespace App\Domains\Goal\Services;

use App\Domains\Goal\Models\Goal;
use App\Domains\Transaction\Services\Ledger;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Collection;

class GoalService
{
    public function __construct(private readonly Ledger $ledger) {}

    /**
     * Every goal with its progress, the soonest due first.
     */
    public function getAll(): Collection
    {
        $goals = Goal::query()->with('categories')->orderBy('due_on')->orderBy('id')->get();
        $this->addProgress($goals);

        return $goals;
    }

    /**
     * Running goals and goals reached before their day: what the home and the kiosk show, so a goal that ended
     * or was reached months ago doesn't sit ahead of the ones still running (ended goals stay on the Budgets page).
     */
    public function getCurrent(): Collection
    {
        $goals = Goal::query()->with('categories')->orderBy('due_on')->orderBy('id')
            ->whereDate('due_on', '>=', Carbon::today())
            ->get();
        $this->addProgress($goals);

        return $goals;
    }

    public function find(int $id): Goal
    {
        $goal = Goal::query()->with('categories')->findOrFail($id);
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
     * @param string $startsOn The owner's own today, as the form sends it
     * @param string $dueOn The goal's last day, which counts in full
     * @param int[] $categoryIds
     */
    public function create(string $name, float $amount, string $startsOn, string $dueOn, array $categoryIds): Goal
    {
        $goal = Goal::create([
            'name' => $name,
            'amount' => $amount,
            'starts_on' => $startsOn,
            'due_on' => $dueOn,
        ]);
        $goal->categories()->attach($categoryIds);

        return $this->find($goal->id);
    }

    /**
     * Changes only what's given: null leaves a field as it is. A goal keeps the day it started, so its pace still runs from there.
     *
     * @param int[]|null $categoryIds Replaces the goal's categories when given
     */
    public function update(int $id, ?string $name = null, ?float $amount = null, ?string $dueOn = null, ?array $categoryIds = null): Goal
    {
        $goal = Goal::findOrFail($id);

        $goal->fill(array_filter([
            'name' => $name,
            'amount' => $amount,
            'due_on' => $dueOn,
        ], fn ($value) => $value !== null))->save();

        if ($categoryIds !== null) {
            $goal->categories()->sync($categoryIds);
        }

        return $this->find($goal->id);
    }

    public function delete(int $id): Goal
    {
        $goal = Goal::findOrFail($id);
        $goal->categories()->detach();
        $goal->delete();

        return $goal;
    }

    /**
     * The goal, its categories' running total on every day from its start to today (or its last day, once that's
     * passed), and the latest transactions since it started.
     *
     * @return array{goal: Goal, running: array{from: string, totals: float[]}, transactions: \Illuminate\Support\Collection}
     */
    public function getDetail(int $id): array
    {
        $goal = $this->find($id);
        $categoryIds = $goal->categories->modelKeys();
        $from = $goal->starts_on->copy()->startOfDay();
        $to = Carbon::today()->min($goal->due_on->copy())->startOfDay();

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
     * Works out every goal's progress with two queries, however many goals there are: each category's all-time total,
     * and its days from the earliest start on. A goal's start balance is its all-time total less what came since it started.
     */
    private function addProgress(Collection $goals): void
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
