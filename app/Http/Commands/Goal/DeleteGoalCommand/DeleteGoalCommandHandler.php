<?php

namespace App\Http\Commands\Goal\DeleteGoalCommand;

use App\Domains\Goal\Services\GoalService;
use Illuminate\Support\Facades\DB;

class DeleteGoalCommandHandler
{
    public function __construct(
        private readonly GoalService $goalService
    ) {}

    public function handle(DeleteGoalCommand $command): DeleteGoalCommandResponse
    {
        return DB::transaction(function () use ($command) {
            $goal = $this->goalService->delete($command->id);

            return new DeleteGoalCommandResponse($goal);
        });
    }
}
