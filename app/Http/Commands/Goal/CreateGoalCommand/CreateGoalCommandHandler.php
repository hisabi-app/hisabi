<?php

namespace App\Http\Commands\Goal\CreateGoalCommand;

use App\Domains\Goal\Services\GoalService;
use Illuminate\Support\Facades\DB;

class CreateGoalCommandHandler
{
    public function __construct(
        private readonly GoalService $goalService
    ) {}

    public function handle(CreateGoalCommand $command): CreateGoalCommandResponse
    {
        return DB::transaction(function () use ($command) {
            $goal = $this->goalService->create(
                name: $command->data['name'],
                amount: (float) $command->data['amount'],
                startsOn: $command->data['starts_on'],
                dueOn: $command->data['due_on'],
                categoryIds: $command->data['category_ids'] ?? [],
                accountIds: $command->data['account_ids'] ?? [],
            );

            return new CreateGoalCommandResponse($goal);
        });
    }
}
