<?php

namespace App\Http\Commands\Account\UpdateAccountCommand;

use App\Domains\Account\Services\AccountService;
use Illuminate\Support\Facades\DB;

class UpdateAccountCommandHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(UpdateAccountCommand $command): UpdateAccountCommandResponse
    {
        $account = DB::transaction(fn () => $this->accountService->update($command->id, $command->data));

        return new UpdateAccountCommandResponse($account, $this->accountService->pastTransactions($account->numbers ?? [], $account->id));
    }
}
