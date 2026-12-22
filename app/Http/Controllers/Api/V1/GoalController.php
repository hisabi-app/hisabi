<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Commands\Goal\CreateGoalCommand\CreateGoalCommand;
use App\Http\Commands\Goal\CreateGoalCommand\CreateGoalCommandHandler;
use App\Http\Commands\Goal\DeleteGoalCommand\DeleteGoalCommand;
use App\Http\Commands\Goal\DeleteGoalCommand\DeleteGoalCommandHandler;
use App\Http\Commands\Goal\UpdateGoalCommand\UpdateGoalCommand;
use App\Http\Commands\Goal\UpdateGoalCommand\UpdateGoalCommandHandler;
use App\Http\Controllers\Controller;
use App\Http\Queries\Goal\GetGoalBalanceQuery\GetGoalBalanceQuery;
use App\Http\Queries\Goal\GetGoalBalanceQuery\GetGoalBalanceQueryHandler;
use App\Http\Queries\Goal\GetGoalDetailQuery\GetGoalDetailQuery;
use App\Http\Queries\Goal\GetGoalDetailQuery\GetGoalDetailQueryHandler;
use App\Http\Queries\Goal\GetGoalsQuery\GetGoalsQuery;
use App\Http\Queries\Goal\GetGoalsQuery\GetGoalsQueryHandler;
use App\Http\Requests\Api\V1\CreateGoalRequest;
use App\Http\Requests\Api\V1\GetGoalBalanceRequest;
use App\Http\Requests\Api\V1\UpdateGoalRequest;
use Illuminate\Http\JsonResponse;

class GoalController extends Controller
{
    public function __construct(
        private readonly GetGoalsQueryHandler $getGoalsQueryHandler,
        private readonly GetGoalDetailQueryHandler $getGoalDetailQueryHandler,
        private readonly GetGoalBalanceQueryHandler $getGoalBalanceQueryHandler,
        private readonly CreateGoalCommandHandler $createGoalCommandHandler,
        private readonly UpdateGoalCommandHandler $updateGoalCommandHandler,
        private readonly DeleteGoalCommandHandler $deleteGoalCommandHandler
    ) {}

    public function index(): JsonResponse
    {
        return $this->getGoalsQueryHandler->handle(new GetGoalsQuery())->toResponse();
    }

    public function detail(int $id): JsonResponse
    {
        return $this->getGoalDetailQueryHandler->handle(new GetGoalDetailQuery(id: $id))->toResponse();
    }

    public function balance(GetGoalBalanceRequest $request): JsonResponse
    {
        $query = new GetGoalBalanceQuery(
            categoryIds: array_map('intval', $request->validated('category_ids') ?? []),
            accountIds: array_map('intval', $request->validated('account_ids') ?? []),
        );

        return $this->getGoalBalanceQueryHandler->handle($query)->toResponse();
    }

    public function store(CreateGoalRequest $request): JsonResponse
    {
        $command = new CreateGoalCommand(
            data: $request->validated()
        );

        return $this->createGoalCommandHandler->handle($command)->toResponse();
    }

    public function update(UpdateGoalRequest $request, int $id): JsonResponse
    {
        $command = new UpdateGoalCommand(
            id: $id,
            data: $request->validated()
        );

        return $this->updateGoalCommandHandler->handle($command)->toResponse();
    }

    public function destroy(int $id): JsonResponse
    {
        $command = new DeleteGoalCommand(id: $id);

        return $this->deleteGoalCommandHandler->handle($command)->toResponse();
    }
}
