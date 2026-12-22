<?php

namespace App\Http\Commands\Brand\MoveBrandToAccountCommand;

use App\Domains\Account\Services\AccountService;
use App\Domains\Transfer\Services\TransferService;
use Illuminate\Support\Facades\DB;

class MoveBrandToAccountCommandHandler
{
    public function __construct(
        private readonly TransferService $transferService,
        private readonly AccountService $accountService,
    ) {}

    public function handle(MoveBrandToAccountCommand $command): MoveBrandToAccountCommandResponse
    {
        // All or nothing: every transaction of the brand moves, or none does
        $moved = DB::transaction(fn () => $this->transferService->moveBrand($command->brandId, $command->accountId, $command->other));

        return new MoveBrandToAccountCommandResponse($moved['moved'], $this->accountService->find($command->accountId));
    }
}
