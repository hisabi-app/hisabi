<?php

namespace App\Http\Commands\Account\DeleteBalanceCheckCommand;

use App\Domains\Account\Services\AccountService;
use Illuminate\Support\Facades\DB;

class DeleteBalanceCheckCommandHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(DeleteBalanceCheckCommand $command): DeleteBalanceCheckCommandResponse
    {
        return DB::transaction(fn () => new DeleteBalanceCheckCommandResponse($this->accountService->deleteCheck($command->id)));
    }
}
