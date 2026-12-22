<?php

namespace App\Http\Commands\Account\CloseAccountCommand;

use App\Domains\Account\Services\AccountService;
use Illuminate\Support\Facades\DB;

class CloseAccountCommandHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(CloseAccountCommand $command): CloseAccountCommandResponse
    {
        return DB::transaction(fn () => new CloseAccountCommandResponse($this->accountService->close($command->id, $command->on)));
    }
}
