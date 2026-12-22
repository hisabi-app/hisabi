<?php

namespace App\Http\Commands\Transfer\DismissTransferCommand;

use App\Domains\Transfer\Services\TransferService;
use Illuminate\Support\Facades\DB;

class DismissTransferCommandHandler
{
    public function __construct(
        private readonly TransferService $transferService
    ) {}

    public function handle(DismissTransferCommand $command): DismissTransferCommandResponse
    {
        DB::transaction(fn () => $this->transferService->dismiss($command->outTransactionId, $command->inTransactionId));

        return new DismissTransferCommandResponse();
    }
}
