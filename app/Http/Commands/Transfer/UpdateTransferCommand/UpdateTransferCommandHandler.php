<?php

namespace App\Http\Commands\Transfer\UpdateTransferCommand;

use App\Domains\Transfer\Services\TransferService;
use Illuminate\Support\Facades\DB;

class UpdateTransferCommandHandler
{
    public function __construct(
        private readonly TransferService $transferService
    ) {}

    public function handle(UpdateTransferCommand $command): UpdateTransferCommandResponse
    {
        return DB::transaction(function () use ($command) {
            $transfer = $this->transferService->update(
                id: $command->id,
                fromAccountId: $command->fromAccountId,
                toAccountId: $command->toAccountId,
                amount: $command->amount,
                receivedAmount: $command->receivedAmount,
                date: $command->date,
                time: $command->time,
                note: $command->note,
                changeNote: $command->changeNote,
            );

            return new UpdateTransferCommandResponse($transfer->legs());
        });
    }
}
