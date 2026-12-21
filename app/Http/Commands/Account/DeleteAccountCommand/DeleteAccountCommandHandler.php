<?php

namespace App\Http\Commands\Account\DeleteAccountCommand;

use App\Domains\Account\Services\AccountService;
use Illuminate\Support\Facades\DB;

class DeleteAccountCommandHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(DeleteAccountCommand $command): DeleteAccountCommandResponse
    {
        return DB::transaction(fn () => new DeleteAccountCommandResponse($this->accountService->delete($command->id)));
    }
}
