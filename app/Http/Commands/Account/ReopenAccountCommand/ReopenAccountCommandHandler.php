<?php

namespace App\Http\Commands\Account\ReopenAccountCommand;

use App\Domains\Account\Services\AccountService;
use Illuminate\Support\Facades\DB;

class ReopenAccountCommandHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(ReopenAccountCommand $command): ReopenAccountCommandResponse
    {
        return DB::transaction(fn () => new ReopenAccountCommandResponse($this->accountService->reopen($command->id)));
    }
}
