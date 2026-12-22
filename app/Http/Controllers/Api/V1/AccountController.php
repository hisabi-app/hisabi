<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Commands\Account\AcceptBalanceCheckCommand\AcceptBalanceCheckCommand;
use App\Http\Commands\Account\AcceptBalanceCheckCommand\AcceptBalanceCheckCommandHandler;
use App\Http\Commands\Account\AddAccountNumberCommand\AddAccountNumberCommand;
use App\Http\Commands\Account\AddAccountNumberCommand\AddAccountNumberCommandHandler;
use App\Http\Commands\Account\AddBalanceCheckCommand\AddBalanceCheckCommand;
use App\Http\Commands\Account\AddBalanceCheckCommand\AddBalanceCheckCommandHandler;
use App\Http\Commands\Account\AddCheckDifferenceCommand\AddCheckDifferenceCommand;
use App\Http\Commands\Account\AddCheckDifferenceCommand\AddCheckDifferenceCommandHandler;
use App\Http\Commands\Account\AssignPastTransactionsCommand\AssignPastTransactionsCommand;
use App\Http\Commands\Account\AssignPastTransactionsCommand\AssignPastTransactionsCommandHandler;
use App\Http\Commands\Account\CloseAccountCommand\CloseAccountCommand;
use App\Http\Commands\Account\CloseAccountCommand\CloseAccountCommandHandler;
use App\Http\Commands\Account\CreateAccountCommand\CreateAccountCommand;
use App\Http\Commands\Account\CreateAccountCommand\CreateAccountCommandHandler;
use App\Http\Commands\Account\DeleteAccountCommand\DeleteAccountCommand;
use App\Http\Commands\Account\DeleteAccountCommand\DeleteAccountCommandHandler;
use App\Http\Commands\Account\DeleteBalanceCheckCommand\DeleteBalanceCheckCommand;
use App\Http\Commands\Account\DeleteBalanceCheckCommand\DeleteBalanceCheckCommandHandler;
use App\Http\Commands\Account\ReopenAccountCommand\ReopenAccountCommand;
use App\Http\Commands\Account\ReopenAccountCommand\ReopenAccountCommandHandler;
use App\Http\Commands\Account\UpdateAccountCommand\UpdateAccountCommand;
use App\Http\Commands\Account\UpdateAccountCommand\UpdateAccountCommandHandler;
use App\Http\Controllers\Controller;
use App\Http\Queries\Account\GetAccountActivityQuery\GetAccountActivityQuery;
use App\Http\Queries\Account\GetAccountActivityQuery\GetAccountActivityQueryHandler;
use App\Http\Queries\Account\GetAccountQuery\GetAccountQuery;
use App\Http\Queries\Account\GetAccountQuery\GetAccountQueryHandler;
use App\Http\Queries\Account\GetAccountSeriesQuery\GetAccountSeriesQuery;
use App\Http\Queries\Account\GetAccountSeriesQuery\GetAccountSeriesQueryHandler;
use App\Http\Queries\Account\GetAccountsQuery\GetAccountsQuery;
use App\Http\Queries\Account\GetAccountsQuery\GetAccountsQueryHandler;
use App\Http\Queries\Account\GetNetWorthSeriesQuery\GetNetWorthSeriesQuery;
use App\Http\Queries\Account\GetNetWorthSeriesQuery\GetNetWorthSeriesQueryHandler;
use App\Http\Queries\Account\GetPastTransactionsQuery\GetPastTransactionsQuery;
use App\Http\Queries\Account\GetPastTransactionsQuery\GetPastTransactionsQueryHandler;
use App\Http\Requests\Api\V1\AddAccountNumberRequest;
use App\Http\Requests\Api\V1\AddBalanceCheckRequest;
use App\Http\Requests\Api\V1\AddCheckDifferenceRequest;
use App\Http\Requests\Api\V1\CloseAccountRequest;
use App\Http\Requests\Api\V1\CreateAccountRequest;
use App\Http\Requests\Api\V1\GetAccountActivityRequest;
use App\Http\Requests\Api\V1\GetAccountSeriesRequest;
use App\Http\Requests\Api\V1\GetNetWorthSeriesRequest;
use App\Http\Requests\Api\V1\GetPastTransactionsRequest;
use App\Http\Requests\Api\V1\UpdateAccountRequest;
use Illuminate\Http\JsonResponse;

class AccountController extends Controller
{
    public function index(GetAccountsQueryHandler $handler): JsonResponse
    {
        return $handler->handle(new GetAccountsQuery())->toResponse();
    }

    public function show(GetAccountQueryHandler $handler, int $id): JsonResponse
    {
        return $handler->handle(new GetAccountQuery(id: $id))->toResponse();
    }

    public function netWorth(GetNetWorthSeriesRequest $request, GetNetWorthSeriesQueryHandler $handler): JsonResponse
    {
        return $handler->handle(new GetNetWorthSeriesQuery(period: $request->validated('period', '1y')))->toResponse();
    }

    public function activity(GetAccountActivityRequest $request, GetAccountActivityQueryHandler $handler, int $id): JsonResponse
    {
        return $handler->handle(new GetAccountActivityQuery(id: $id, before: $request->validated('before')))->toResponse();
    }

    public function series(GetAccountSeriesRequest $request, GetAccountSeriesQueryHandler $handler, int $id): JsonResponse
    {
        return $handler->handle(new GetAccountSeriesQuery(id: $id, period: $request->validated('period', '1y')))->toResponse();
    }

    public function past(GetPastTransactionsRequest $request, GetPastTransactionsQueryHandler $handler): JsonResponse
    {
        $query = new GetPastTransactionsQuery(
            numbers: array_map('strval', $request->validated('numbers') ?? []),
            accountId: $request->validated('account') !== null ? (int) $request->validated('account') : null,
        );

        return $handler->handle($query)->toResponse();
    }

    public function store(CreateAccountRequest $request, CreateAccountCommandHandler $handler): JsonResponse
    {
        return $handler->handle(new CreateAccountCommand(data: $request->validated()))->toResponse();
    }

    public function update(UpdateAccountRequest $request, UpdateAccountCommandHandler $handler, int $id): JsonResponse
    {
        return $handler->handle(new UpdateAccountCommand(id: $id, data: $request->validated()))->toResponse();
    }

    public function close(CloseAccountRequest $request, CloseAccountCommandHandler $handler, int $id): JsonResponse
    {
        return $handler->handle(new CloseAccountCommand(id: $id, on: $request->validated('on')))->toResponse();
    }

    public function reopen(ReopenAccountCommandHandler $handler, int $id): JsonResponse
    {
        return $handler->handle(new ReopenAccountCommand(id: $id))->toResponse();
    }

    public function destroy(DeleteAccountCommandHandler $handler, int $id): JsonResponse
    {
        return $handler->handle(new DeleteAccountCommand(id: $id))->toResponse();
    }

    public function assignPast(AssignPastTransactionsCommandHandler $handler, int $id): JsonResponse
    {
        return $handler->handle(new AssignPastTransactionsCommand(id: $id))->toResponse();
    }

    public function addNumber(AddAccountNumberRequest $request, AddAccountNumberCommandHandler $handler, int $id): JsonResponse
    {
        return $handler->handle(new AddAccountNumberCommand(id: $id, number: (string) $request->validated('number')))->toResponse();
    }

    public function addCheck(AddBalanceCheckRequest $request, AddBalanceCheckCommandHandler $handler, int $id): JsonResponse
    {
        $command = new AddBalanceCheckCommand(
            id: $id,
            balance: (float) $request->validated('balance'),
            on: $request->validated('on'),
            time: $request->validated('time'),
        );

        return $handler->handle($command)->toResponse();
    }

    public function destroyCheck(DeleteBalanceCheckCommandHandler $handler, int $id): JsonResponse
    {
        return $handler->handle(new DeleteBalanceCheckCommand(id: $id))->toResponse();
    }

    // "Add the difference": the gap before a check, as a transaction on that day
    public function addCheckDifference(AddCheckDifferenceRequest $request, AddCheckDifferenceCommandHandler $handler, int $id): JsonResponse
    {
        $command = new AddCheckDifferenceCommand(id: $id, difference: (float) $request->validated('difference'));

        return $handler->handle($command)->toResponse();
    }

    // "It's right": the gap before a check is let be
    public function acceptCheck(AcceptBalanceCheckCommandHandler $handler, int $id): JsonResponse
    {
        return $handler->handle(new AcceptBalanceCheckCommand(id: $id))->toResponse();
    }
}
