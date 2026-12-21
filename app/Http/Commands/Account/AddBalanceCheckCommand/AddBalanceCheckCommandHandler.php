<?php

namespace App\Http\Commands\Account\AddBalanceCheckCommand;

use App\Domains\Account\Services\AccountService;
use App\Domains\Account\Models\Account;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AddBalanceCheckCommandHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(AddBalanceCheckCommand $command): AddBalanceCheckCommandResponse
    {
        return DB::transaction(function () use ($command) {
            $account = Account::query()->findOrFail($command->id);
            $check = $this->accountService->addCheck($account, $command->balance, $command->on ?? Carbon::today()->toDateString(), $command->time);

            return new AddBalanceCheckCommandResponse($check->fresh(), $this->accountService->find($account->id));
        });
    }
}
