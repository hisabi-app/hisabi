<?php

namespace App\Http\Commands\Budget\CreateBudgetCommand;

use App\Domains\Budget\Services\BudgetService;
use Illuminate\Support\Facades\DB;

class CreateBudgetCommandHandler
{
    public function __construct(
        private readonly BudgetService $budgetService
    ) {}

    public function handle(CreateBudgetCommand $command): CreateBudgetCommandResponse
    {
        return DB::transaction(function () use ($command) {
            $budget = $this->budgetService->create(
                name: $command->data['name'],
                amount: (float) $command->data['amount'],
                reoccurrence: $command->data['reoccurrence'],
                startAt: $command->data['start_at'],
                endAt: $command->data['end_at'] ?? null,
                categoryIds: $command->data['category_ids'],
            );
            return new CreateBudgetCommandResponse($budget);
        });
    }
}
