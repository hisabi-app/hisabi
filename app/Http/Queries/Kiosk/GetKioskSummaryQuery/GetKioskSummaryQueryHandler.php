<?php

namespace App\Http\Queries\Kiosk\GetKioskSummaryQuery;

use App\Domains\AI\Services\AssistantService;
use App\Domains\Budget\Services\BudgetService;
use App\Domains\Goal\Services\GoalService;
use App\Domains\Category\Models\Category;
use App\Domains\Home\Services\HomeService;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\Ledger;

class GetKioskSummaryQueryHandler
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly BudgetService $budgetService,
        private readonly GoalService $goalService,
        private readonly HomeService $homeService,
        private readonly AssistantService $assistantService
    ) {}

    public function handle(GetKioskSummaryQuery $query): GetKioskSummaryQueryResponse
    {
        $now = now();
        [$lastMonthStart, $sameTimeLastMonth] = $this->homeService->sameTimeLastMonth($now);

        return new GetKioskSummaryQueryResponse(
            spent: $this->ledger->spending([$now->copy()->startOfMonth(), $now]),
            spentLastMonthToDate: $this->ledger->spending([$lastMonthStart, $sameTimeLastMonth]),
            budgets: $this->budgetService->getCurrent(),
            daily: $this->ledger->runningDaily($now->copy()->startOfMonth(), $now),
            lastMonthDaily: $this->ledger->runningDaily($lastMonthStart, $lastMonthStart->copy()->endOfMonth()),
            // What the wall draws for each category: id, name, color, icon and total
            categories: $this->ledger->byCategory(Category::EXPENSES, [$now->copy()->startOfMonth(), $now])
                ->map(fn (array $category) => collect($category)->except('count')->all())
                ->all(),
            // The one added last, so the wall shows that a new SMS landed (SMS dates carry no time of day)
            // A transfer leg isn't spending or income: the footer shows the latest that is
            // Its account too, so the footer can show the amount in its own currency rather than assuming the app's
            latest: Transaction::query()->where('kind', Transaction::STANDARD)->with(['brand.category', 'account'])->orderByDesc('id')->first(),
            assistant: $this->assistant(),
            // Only running goals: the wall has few slots, and an ended goal would fill one forever
            goals: $this->goalService->getCurrent()
        );
    }

    /**
     * Whether the Ask button shows (and can listen), with a few questions to ask by tapping.
     */
    private function assistant(): array
    {
        $enabled = $this->assistantService->enabled();

        return [
            'enabled' => $enabled,
            'voice' => $enabled && $this->assistantService->hasVoice(),
            'suggestions' => $enabled ? $this->assistantService->suggestions() : [],
        ];
    }
}
