<?php

namespace App\Http\Commands\Goal\CreateGoalCommand;

use App\Domains\Goal\Models\Goal;
use App\Http\Resources\GoalResource;
use Illuminate\Http\JsonResponse;

readonly class CreateGoalCommandResponse
{
    public function __construct(
        private Goal $goal
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'goal' => new GoalResource($this->goal),
        ], 201);
    }
}
