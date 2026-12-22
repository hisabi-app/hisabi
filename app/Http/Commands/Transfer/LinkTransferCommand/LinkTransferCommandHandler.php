<?php

namespace App\Http\Commands\Transfer\LinkTransferCommand;

use App\Domains\Transfer\Services\TransferService;
use Illuminate\Support\Facades\DB;

class LinkTransferCommandHandler
{
    public function __construct(
        private readonly TransferService $transferService
    ) {}

    public function handle(LinkTransferCommand $command): LinkTransferCommandResponse
    {
        $transfer = DB::transaction(fn () => $this->transferService->link($command->outTransactionId, $command->inTransactionId));

        return new LinkTransferCommandResponse($transfer->legs());
    }
}
