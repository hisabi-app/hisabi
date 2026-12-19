<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Commands\AI\UndoAiChangeCommand\UndoAiChangeCommand;
use App\Http\Commands\AI\UndoAiChangeCommand\UndoAiChangeCommandHandler;
use App\Http\Controllers\Controller;
use App\Http\Queries\AI\GetAiChangesQuery\GetAiChangesQuery;
use App\Http\Queries\AI\GetAiChangesQuery\GetAiChangesQueryHandler;
use App\Http\Requests\Api\V1\GetAiChangesRequest;
use Illuminate\Http\JsonResponse;

// Settings → Changes made by AI apps: what they changed, and undoing it
class AiChangeController extends Controller
{
    public function __construct(
        private readonly GetAiChangesQueryHandler $getAiChangesQueryHandler,
        private readonly UndoAiChangeCommandHandler $undoAiChangeCommandHandler
    ) {}

    public function index(GetAiChangesRequest $request): JsonResponse
    {
        $query = new GetAiChangesQuery(limit: (int) ($request->validated('limit') ?? 5));

        return $this->getAiChangesQueryHandler->handle($query)->toResponse();
    }

    public function undo(string $group): JsonResponse
    {
        $command = new UndoAiChangeCommand(group: $group);

        return $this->undoAiChangeCommandHandler->handle($command)->toResponse();
    }
}
