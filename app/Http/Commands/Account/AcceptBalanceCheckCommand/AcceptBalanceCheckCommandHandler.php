<?php

namespace App\Http\Commands\Account\AcceptBalanceCheckCommand;

use App\Domains\Account\Services\AccountService;
use Illuminate\Support\Facades\DB;

class AcceptBalanceCheckCommandHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(AcceptBalanceCheckCommand $command): AcceptBalanceCheckCommandResponse
    {
        return DB::transaction(fn () => new AcceptBalanceCheckCommandResponse($this->accountService->acceptCheck($command->id)));
    }
}
