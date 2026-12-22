<?php

namespace App\Http\Commands\Transfer\CreateTransferCommand;

use App\Domains\Transfer\Services\TransferService;
use Illuminate\Support\Facades\DB;

class CreateTransferCommandHandler
{
    public function __construct(
        private readonly TransferService $transferService
    ) {}

    public function handle(CreateTransferCommand $command): CreateTransferCommandResponse
    {
        return DB::transaction(function () use ($command) {
            $at = $command->time !== null && $command->time !== ''
                ? $command->date . ' ' . (strlen($command->time) === 5 ? $command->time . ':00' : $command->time)
                : $command->date;

            $transfer = $this->transferService->create(
                fromAccountId: $command->fromAccountId,
                toAccountId: $command->toAccountId,
                amount: $command->amount,
                receivedAmount: $command->receivedAmount,
                at: $at,
                note: $command->note !== '' ? $command->note : null,
            );

            return new CreateTransferCommandResponse($transfer->legs());
        });
    }
}
