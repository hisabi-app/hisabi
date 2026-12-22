<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Account\Models\Account;
use App\Domains\AI\Services\ChangeRecorder;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('close_account')]
#[Title('Close an account')]
#[Description(
    'Closes an account, given by its id (from list_accounts) or name, on a day (today by default): it leaves the sidebar and the account '
    . 'pickers, still counts in net worth for the months before it closed, and keeps its numbers, so a late SMS still finds it. Nothing '
    . 'is deleted. The change is logged and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class CloseAccount extends AccountTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->whichSchema($schema),
            'on' => $schema->string()->description('The day it closed, YYYY-MM-DD, in the owner\'s local calendar; today by default. Not in the future.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $account = $this->accountFrom($request);
        $on = $this->day($request, 'on');

        if ($account->isClosed()) {
            throw ValidationException::withMessages([
                $request->filled('id') ? 'id' : 'account' => "{$account->name} was closed on {$account->closed_on->toDateString()} already.",
            ]);
        }

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($account, $on) {
            $before = Account::query()->lockForUpdate()->findOrFail($account->id)->getAttributes();
            $closed = $this->accounts->close($account->id, $on);
            $change->updated($closed, $before);

            return [
                'account' => $closed,
                'summary' => "Closed the account {$account->name} on " . $this->onDay($closed->closed_on->toDateString()),
                'group' => $change->group(),
            ];
        });

        return $this->answer([
            'account' => $this->accountRow($result['account']),
            'change' => $this->change($result['group'], $result['summary']),
        ]);
    }
}
