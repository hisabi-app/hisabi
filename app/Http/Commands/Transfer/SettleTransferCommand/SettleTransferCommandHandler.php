<?php

namespace App\Http\Commands\Transfer\SettleTransferCommand;

use App\Domains\Transfer\Services\TransferService;
use Illuminate\Support\Facades\DB;

class SettleTransferCommandHandler
{
    public function __construct(
        private readonly TransferService $transferService
    ) {}

    public function handle(SettleTransferCommand $command): SettleTransferCommandResponse
    {
        return new SettleTransferCommandResponse(DB::transaction(fn () => $this->transferService->settle(
            legId: $command->transactionId,
            accountId: $command->accountId,
            untracked: $command->untracked,
            brandId: $command->brandId,
        )));
    }
}
