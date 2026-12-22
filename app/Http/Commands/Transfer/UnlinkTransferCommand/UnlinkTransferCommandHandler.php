<?php

namespace App\Http\Commands\Transfer\UnlinkTransferCommand;

use App\Domains\Transfer\Services\TransferService;
use Illuminate\Support\Facades\DB;

class UnlinkTransferCommandHandler
{
    public function __construct(
        private readonly TransferService $transferService
    ) {}

    public function handle(UnlinkTransferCommand $command): UnlinkTransferCommandResponse
    {
        return new UnlinkTransferCommandResponse(DB::transaction(fn () => $this->transferService->unlink($command->id)));
    }
}
