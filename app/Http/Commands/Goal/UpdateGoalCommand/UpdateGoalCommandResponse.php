<?php

namespace App\Http\Commands\Goal\UpdateGoalCommand;

use App\Domains\Goal\Models\Goal;
use App\Http\Resources\GoalResource;
use Illuminate\Http\JsonResponse;

readonly class UpdateGoalCommandResponse
{
    public function __construct(
        private Goal $goal
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'goal' => new GoalResource($this->goal),
        ]);
    }
}
