<?php

namespace App\Http\Commands\Account\AddCheckDifferenceCommand;

use App\Domains\Account\Services\AccountService;
use Illuminate\Support\Facades\DB;

class AddCheckDifferenceCommandHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(AddCheckDifferenceCommand $command): AddCheckDifferenceCommandResponse
    {
        // The check is locked first, so a second tap waits and then finds nothing left to add
        return DB::transaction(function () use ($command) {
            ['transaction' => $transaction, 'account' => $account] = $this->accountService->addDifference($command->id, $command->difference);

            return new AddCheckDifferenceCommandResponse($transaction, $account);
        });
    }
}
