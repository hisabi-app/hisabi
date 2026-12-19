<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Commands\AI\RevokeAiAppCommand\RevokeAiAppCommand;
use App\Http\Commands\AI\RevokeAiAppCommand\RevokeAiAppCommandHandler;
use App\Http\Controllers\Controller;
use App\Http\Queries\AI\GetAiAppsQuery\GetAiAppsQuery;
use App\Http\Queries\AI\GetAiAppsQuery\GetAiAppsQueryHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Settings → AI apps: the apps connected over MCP, and revoking one
class AiAppController extends Controller
{
    public function __construct(
        private readonly GetAiAppsQueryHandler $getAiAppsQueryHandler,
        private readonly RevokeAiAppCommandHandler $revokeAiAppCommandHandler
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = new GetAiAppsQuery(userId: $request->user()->id);

        return $this->getAiAppsQueryHandler->handle($query)->toResponse();
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $command = new RevokeAiAppCommand(clientId: $id, userId: $request->user()->id);

        return $this->revokeAiAppCommandHandler->handle($command)->toResponse();
    }
}
