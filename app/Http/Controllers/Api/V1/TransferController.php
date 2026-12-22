<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Commands\Transfer\CreateTransferCommand\CreateTransferCommand;
use App\Http\Commands\Transfer\CreateTransferCommand\CreateTransferCommandHandler;
use App\Http\Commands\Transfer\DeleteTransferCommand\DeleteTransferCommand;
use App\Http\Commands\Transfer\DeleteTransferCommand\DeleteTransferCommandHandler;
use App\Http\Commands\Transfer\DismissTransferCommand\DismissTransferCommand;
use App\Http\Commands\Transfer\DismissTransferCommand\DismissTransferCommandHandler;
use App\Http\Commands\Transfer\LinkTransferCommand\LinkTransferCommand;
use App\Http\Commands\Transfer\LinkTransferCommand\LinkTransferCommandHandler;
use App\Http\Commands\Transfer\SettleTransferCommand\SettleTransferCommand;
use App\Http\Commands\Transfer\SettleTransferCommand\SettleTransferCommandHandler;
use App\Http\Commands\Transfer\UnlinkTransferCommand\UnlinkTransferCommand;
use App\Http\Commands\Transfer\UnlinkTransferCommand\UnlinkTransferCommandHandler;
use App\Http\Commands\Transfer\UpdateTransferCommand\UpdateTransferCommand;
use App\Http\Commands\Transfer\UpdateTransferCommand\UpdateTransferCommandHandler;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CreateTransferRequest;
use App\Http\Requests\Api\V1\SettleTransferRequest;
use App\Http\Requests\Api\V1\TransferPairRequest;
use App\Http\Requests\Api\V1\UpdateTransferRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class TransferController extends Controller
{
    public function store(CreateTransferRequest $request, CreateTransferCommandHandler $handler): JsonResponse
    {
        $command = new CreateTransferCommand(
            fromAccountId: (int) $request->validated('from_account_id'),
            toAccountId: (int) $request->validated('to_account_id'),
            amount: (float) $request->validated('amount'),
            receivedAmount: self::float($request->validated('received_amount')),
            date: $request->validated('created_at'),
            time: $request->validated('time'),
            note: $request->validated('note'),
        );

        return $handler->handle($command)->toResponse();
    }

    public function update(UpdateTransferRequest $request, UpdateTransferCommandHandler $handler, int $id): JsonResponse
    {
        $command = new UpdateTransferCommand(
            id: $id,
            fromAccountId: self::int($request->validated('from_account_id')),
            toAccountId: self::int($request->validated('to_account_id')),
            amount: (float) $request->validated('amount'),
            receivedAmount: self::float($request->validated('received_amount')),
            date: $request->validated('created_at'),
            time: $request->validated('time'),
            note: $request->validated('note'),
            changeNote: array_key_exists('note', $request->validated()),
        );

        return $handler->handle($command)->toResponse();
    }

    public function destroy(DeleteTransferCommandHandler $handler, int $id): JsonResponse
    {
        return $handler->handle(new DeleteTransferCommand(id: $id))->toResponse();
    }

    public function link(TransferPairRequest $request, LinkTransferCommandHandler $handler): JsonResponse
    {
        $command = new LinkTransferCommand(
            outTransactionId: (int) $request->validated('out_transaction_id'),
            inTransactionId: (int) $request->validated('in_transaction_id'),
        );

        return $handler->handle($command)->toResponse();
    }

    public function unlink(UnlinkTransferCommandHandler $handler, int $id): JsonResponse
    {
        return $handler->handle(new UnlinkTransferCommand(id: $id))->toResponse();
    }

    public function dismiss(TransferPairRequest $request, DismissTransferCommandHandler $handler): Response
    {
        $command = new DismissTransferCommand(
            outTransactionId: (int) $request->validated('out_transaction_id'),
            inTransactionId: (int) $request->validated('in_transaction_id'),
        );

        return $handler->handle($command)->toResponse();
    }

    public function settle(SettleTransferRequest $request, SettleTransferCommandHandler $handler, int $id): JsonResponse
    {
        $command = new SettleTransferCommand(
            transactionId: $id,
            accountId: self::int($request->validated('account_id')),
            untracked: (bool) $request->validated('untracked'),
            brandId: self::int($request->validated('brand_id')),
        );

        return $handler->handle($command)->toResponse();
    }

    private static function int(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    private static function float(mixed $value): ?float
    {
        return $value === null || $value === '' ? null : (float) $value;
    }
}
