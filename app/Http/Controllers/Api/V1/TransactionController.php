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
use App\Http\Requests\Api\V1\CreateTransactionRequest;
use App\Http\Requests\Api\V1\UpdateTransactionRequest;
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
        private readonly DeleteTransactionCommandHandler $deleteTransactionCommandHandler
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
            data: $request->validated()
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

    public function destroy(int $id): JsonResponse
    {
        $command = new DeleteTransactionCommand(
            id: $id
        );

        return $this->deleteTransactionCommandHandler->handle($command)->toResponse();
    }
}

