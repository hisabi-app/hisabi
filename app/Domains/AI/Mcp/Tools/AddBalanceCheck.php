<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Account\Models\BalanceCheck;
use App\Domains\AI\Services\ChangeRecorder;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('add_balance_check')]
#[Title('Set an account\'s balance')]
#[Description(
    'Records an account\'s balance on a day as its bank shows it (what it holds, or what\'s owed on a card or a loan), like "Update '
    . 'balance" on its page: from then on its balance runs from there, with the money in and out after it. The account is given by its '
    . 'id (from list_accounts) or name. The day is required and not in the future; without a time the balance stands at the end of '
    . 'that day, after every transaction on it. The change is logged and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class AddBalanceCheck extends AccountTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->whichSchema($schema),
            ...$this->balanceSchema($schema, required: true),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $account = $this->accountFrom($request);
        $check = $this->balanceFrom($request, required: true);

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($account, $check) {
            $added = $this->accounts->addCheck($account, $check['balance'], $check['on'], $check['time'], BalanceCheck::AI);
            $change->created($added);
            $what = $account->isDebt() ? "what's owed on {$account->name}" : "{$account->name}'s balance";

            return [
                'summary' => "Set {$what} to " . $this->money($check['balance']) . ' on ' . $this->onDay($check['on']),
                'group' => $change->group(),
            ];
        });

        return $this->answer([
            // Its balance now, with the check counted
            'account' => $this->accountRow($this->accounts->find($account->id)),
            'change' => $this->change($result['group'], $result['summary']),
        ]);
    }
}
