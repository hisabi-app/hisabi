<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\AI\Services\ChangeRecorder;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('create_account')]
#[Title('Add an account')]
#[Description(
    'Adds an account, the way the Accounts page does: a name, its kind (current, savings, cash, credit_card, investment, property, other or loan; '
    . 'cards and loans are debts; other is an asset that isn\'t cash or an investment, like school fees paid ahead, a deposit or money lent, '
    . 'which counts in net worth only, never in cash, savings or investments), the card and account numbers its SMS carry (3 to 6 digits as the SMS shows them, each on one account '
    . 'only: new SMS naming one land on this account), a card\'s limit, statement and due days, whether to leave it out of net worth, and '
    . 'optionally its balance on a day as the bank shows it (what it holds, or what\'s owed on a card or loan), where its balance starts. '
    . 'Transactions already in Hisabi stay where they are. The change is logged and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class CreateAccount extends AccountTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('The account\'s name, like "Everyday" or "Visa". 60 characters at most.')->required(),
            'kind' => $schema->string()->enum(Account::KINDS)->description('What kind of account it is: other for an asset that isn\'t cash or an investment (fees paid ahead, a deposit, money lent).')->required(),
            'numbers' => $schema->array()->items($schema->string())->description('Card and account numbers as its SMS show them, like ["4821"]: 3 to 6 digits each.'),
            'credit_limit' => $schema->number()->description('A card\'s credit limit.'),
            'statement_day' => $schema->integer()->min(1)->max(31)->description('A card\'s statement day of the month.'),
            'due_day' => $schema->integer()->min(1)->max(31)->description('The day of the month a card or loan payment is due.'),
            'exclude_from_totals' => $schema->boolean()->description('Leave it out of net worth (it\'s still listed). False by default.'),
            ...$this->balanceSchema($schema, required: false),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate([...self::fieldRules(required: true), ...self::numberRules('numbers')], self::fieldMessages());
        $start = $this->balanceFrom($request, required: false);
        $numbers = array_map('strval', $request->get('numbers') ?? []);

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($request, $numbers, $start) {
            $account = $this->accounts->create(
                name: trim($request->string('name')->value()),
                kind: $request->string('kind')->value(),
                numbers: $numbers,
                creditLimit: filled($request->get('credit_limit')) ? round((float) $request->get('credit_limit'), 3) : null,
                statementDay: filled($request->get('statement_day')) ? (int) $request->get('statement_day') : null,
                dueDay: filled($request->get('due_day')) ? (int) $request->get('due_day') : null,
                excludeFromTotals: $request->boolean('exclude_from_totals'),
                balance: $start['balance'],
                on: $start['on'],
                time: $start['time'],
                source: BalanceCheck::AI,
            );

            $change->created($account);
            // Its starting balance, if one was given; undo removes it before the account
            BalanceCheck::query()->where('account_id', $account->id)->get()->each(fn (BalanceCheck $check) => $change->created($check));

            return [
                'account' => $account,
                'summary' => 'Added the account ' . $this->accountName($account),
                'group' => $change->group(),
            ];
        });

        return $this->answer(array_filter([
            'account' => $this->accountRow($result['account']),
            'earlier_transactions' => $this->earlier($result['account'], $numbers),
            'change' => $this->change($result['group'], $result['summary']),
        ], fn ($value) => $value !== null));
    }
}
