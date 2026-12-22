<?php

namespace App\Http\Commands\Transfer\DeleteTransferCommand;

use App\Domains\Transfer\Services\TransferService;
use Illuminate\Support\Facades\DB;

class DeleteTransferCommandHandler
{
    public function __construct(
        private readonly TransferService $transferService
    ) {}

    public function handle(DeleteTransferCommand $command): DeleteTransferCommandResponse
    {
        return new DeleteTransferCommandResponse(DB::transaction(fn () => $this->transferService->delete($command->id)));
    }
}
