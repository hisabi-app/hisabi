<?php

namespace App\Http\Commands\Goal\UpdateGoalCommand;

use App\Domains\Goal\Services\GoalService;
use Illuminate\Support\Facades\DB;

class UpdateGoalCommandHandler
{
    public function __construct(
        private readonly GoalService $goalService
    ) {}

    public function handle(UpdateGoalCommand $command): UpdateGoalCommandResponse
    {
        return DB::transaction(function () use ($command) {
            $goal = $this->goalService->update(
                $command->id,
                name: $command->data['name'] ?? null,
                amount: isset($command->data['amount']) ? (float) $command->data['amount'] : null,
                dueOn: $command->data['due_on'] ?? null,
                categoryIds: $command->data['category_ids'] ?? null,
                accountIds: $command->data['account_ids'] ?? null,
            );

            return new UpdateGoalCommandResponse($goal);
        });
    }
}
