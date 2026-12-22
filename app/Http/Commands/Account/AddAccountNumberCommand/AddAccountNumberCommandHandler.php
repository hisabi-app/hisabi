<?php

namespace App\Http\Commands\Account\AddAccountNumberCommand;

use App\Domains\Account\Services\AccountService;
use Illuminate\Support\Facades\DB;

class AddAccountNumberCommandHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(AddAccountNumberCommand $command): AddAccountNumberCommandResponse
    {
        $result = DB::transaction(fn () => $this->accountService->addNumber($command->id, $command->number));

        return new AddAccountNumberCommandResponse($result['account'], $result['moved']);
    }
}
