<?php

namespace App\Http\Commands\Account\AssignPastTransactionsCommand;

use App\Domains\Account\Services\AccountService;
use Illuminate\Support\Facades\DB;

class AssignPastTransactionsCommandHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(AssignPastTransactionsCommand $command): AssignPastTransactionsCommandResponse
    {
        $moved = DB::transaction(fn () => $this->accountService->assignPast($command->id));

        return new AssignPastTransactionsCommandResponse($moved, $this->accountService->find($command->id));
    }
}
