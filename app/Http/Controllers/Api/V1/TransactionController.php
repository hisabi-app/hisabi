<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Queries\Transaction\GetTransactionsQuery\GetTransactionsQuery;
use App\Http\Queries\Transaction\GetTransactionsQuery\GetTransactionsQueryHandler;
use App\Http\Queries\Transaction\ExportTransactionsQuery\ExportTransactionsQuery;
use App\Http\Queries\Transaction\ExportTransactionsQuery\ExportTransactionsQueryHandler;
use App\Http\Commands\Transaction\CreateTransactionCommand\CreateTransactionCommand;
use App\Http\Commands\Transaction\CreateTransactionCommand\CreateTransactionCommandHandler;
use App\Http\Commands\Transaction\UpdateTransactionCommand\UpdateTransactionCommand;
use App\Http\Commands\Transaction\UpdateTransactionCommand\UpdateTransactionCommandHandler;
use App\Http\Commands\Transaction\DeleteTransactionCommand\DeleteTransactionCommand;
use App\Http\Commands\Transaction\DeleteTransactionCommand\DeleteTransactionCommandHandler;
use App\Http\Commands\Transaction\ChangeTransactionsBrandCommand\ChangeTransactionsBrandCommand;
use App\Http\Commands\Transaction\ChangeTransactionsBrandCommand\ChangeTransactionsBrandCommandHandler;
use App\Http\Commands\Transaction\ChangeTransactionsAccountCommand\ChangeTransactionsAccountCommand;
use App\Http\Commands\Transaction\ChangeTransactionsAccountCommand\ChangeTransactionsAccountCommandHandler;
use App\Http\Requests\Api\V1\CreateTransactionRequest;
use App\Http\Requests\Api\V1\UpdateTransactionRequest;
use App\Http\Requests\Api\V1\ChangeTransactionsBrandRequest;
use App\Http\Requests\Api\V1\ChangeTransactionsAccountRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TransactionController extends Controller
{
    public function __construct(
        private readonly GetTransactionsQueryHandler $getTransactionsQueryHandler,
        private readonly ExportTransactionsQueryHandler $exportTransactionsQueryHandler,
        private readonly CreateTransactionCommandHandler $createTransactionCommandHandler,
        private readonly UpdateTransactionCommandHandler $updateTransactionCommandHandler,
        private readonly DeleteTransactionCommandHandler $deleteTransactionCommandHandler,
        private readonly ChangeTransactionsBrandCommandHandler $changeTransactionsBrandCommandHandler,
        private readonly ChangeTransactionsAccountCommandHandler $changeTransactionsAccountCommandHandler
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = new GetTransactionsQuery(
            perPage: (int) $request->get('perPage', 50)
        );

        return $this->getTransactionsQueryHandler->handle($query)->toResponse();
    }

    public function export(): StreamedResponse
    {
        $query = new ExportTransactionsQuery();

        return $this->exportTransactionsQueryHandler->handle($query)->toResponse();
    }

    public function store(CreateTransactionRequest $request): JsonResponse
    {
        $command = new CreateTransactionCommand(
            data: $request->validated(),
            user: $request->user()
        );

        return $this->createTransactionCommandHandler->handle($command)->toResponse();
    }

    public function update(UpdateTransactionRequest $request, int $id): JsonResponse
    {
        $command = new UpdateTransactionCommand(
            id: $id,
            data: $request->validated()
        );

        return $this->updateTransactionCommandHandler->handle($command)->toResponse();
    }

    public function changeBrand(ChangeTransactionsBrandRequest $request): JsonResponse
    {
        $command = new ChangeTransactionsBrandCommand(
            ids: array_map('intval', $request->validated('ids')),
            brandId: (int) $request->validated('brand_id')
        );

        return $this->changeTransactionsBrandCommandHandler->handle($command)->toResponse();
    }

    public function changeAccount(ChangeTransactionsAccountRequest $request): JsonResponse
    {
        $accountId = $request->validated('account_id');

        $command = new ChangeTransactionsAccountCommand(
            ids: array_map('intval', $request->validated('ids')),
            accountId: $accountId !== null ? (int) $accountId : null
        );

        return $this->changeTransactionsAccountCommandHandler->handle($command)->toResponse();
    }

    public function destroy(int $id): JsonResponse
    {
        $command = new DeleteTransactionCommand(
            id: $id
        );

        return $this->deleteTransactionCommandHandler->handle($command)->toResponse();
    }
}

