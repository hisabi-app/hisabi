<?php

namespace App\Http\Commands\Goal\DeleteGoalCommand;

use App\Domains\Goal\Models\Goal;
use Illuminate\Http\JsonResponse;

readonly class DeleteGoalCommandResponse
{
    public function __construct(
        private Goal $goal
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            // Plain fields only: a deleted goal has no progress to work out
            'goal' => $this->goal->only(['id', 'name']),
        ]);
    }
}
