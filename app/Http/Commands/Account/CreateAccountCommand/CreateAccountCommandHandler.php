<?php

namespace App\Http\Commands\Account\CreateAccountCommand;

use App\Domains\Account\Services\AccountService;
use Illuminate\Support\Facades\DB;

class CreateAccountCommandHandler
{
    public function __construct(
        private readonly AccountService $accountService
    ) {}

    public function handle(CreateAccountCommand $command): CreateAccountCommandResponse
    {
        $account = DB::transaction(fn () => $this->accountService->create(
            name: $command->data['name'],
            kind: $command->data['kind'],
            numbers: $command->data['numbers'] ?? [],
            creditLimit: isset($command->data['credit_limit']) ? (float) $command->data['credit_limit'] : null,
            statementDay: isset($command->data['statement_day']) ? (int) $command->data['statement_day'] : null,
            dueDay: isset($command->data['due_day']) ? (int) $command->data['due_day'] : null,
            excludeFromTotals: (bool) ($command->data['exclude_from_totals'] ?? false),
            balance: isset($command->data['balance']) ? (float) $command->data['balance'] : null,
            on: $command->data['on'] ?? null,
            time: $command->data['time'] ?? null,
            currency: $command->data['currency'] ?? null,
        ));

        // Read after the write, outside its transaction: every stored SMS that names a number
        return new CreateAccountCommandResponse($account, $this->accountService->pastTransactions($account->numbers ?? [], $account->id));
    }
}
