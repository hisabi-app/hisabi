<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Account\Models\Account;
use App\Domains\AI\Mcp\Tools\Concerns\RecordsBalanceChecks;
use App\Domains\AI\Services\ChangeRecorder;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('update_account')]
#[Title('Change an account')]
#[Description(
    'Changes an account, given by its id (from list_accounts) or name: its name, kind, a card\'s limit, statement and due days, whether '
    . 'it\'s left out of net worth, and its card and account numbers, which are added (add_numbers) or removed (remove_numbers), never '
    . 'replaced whole. What isn\'t given stays as it is; null clears the limit or a day. A number is 3 to 6 digits as the SMS shows them, '
    . 'on one account only: new SMS naming an added number land on this account, and transactions already in Hisabi stay where they are. '
    . 'Its balance changes with add_balance_check, not here. The change is logged and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class UpdateAccount extends AccountTool
{
    use RecordsBalanceChecks;

    // Cleared when given as null
    private const CLEARABLE = ['credit_limit', 'statement_day', 'due_day'];

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->whichSchema($schema),
            'name' => $schema->string()->description('A new name, 60 characters at most.'),
            'kind' => $schema->string()->enum(Account::KINDS)->description('A new kind: other for an asset that isn\'t cash or an investment (fees paid ahead, a deposit, money lent), counted in net worth only.'),
            'add_numbers' => $schema->array()->items($schema->string())->description('Card or account numbers to add, as its SMS show them, like ["4821"].'),
            'remove_numbers' => $schema->array()->items($schema->string())->description('Numbers to take off it.'),
            'credit_limit' => $schema->number()->description('A card\'s credit limit; null clears it.'),
            'statement_day' => $schema->integer()->min(1)->max(31)->description('A card\'s statement day of the month; null clears it.'),
            'due_day' => $schema->integer()->min(1)->max(31)->description('The day of the month a card or loan payment is due; null clears it.'),
            'exclude_from_totals' => $schema->boolean()->description('Leave it out of net worth (true), or count it (false).'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate([
            ...self::fieldRules(required: false),
            ...self::numberRules('add_numbers'),
            ...self::numberRules('remove_numbers'),
        ], self::fieldMessages());

        $account = $this->accountFrom($request);
        $arguments = $request->all();
        $changes = array_filter([
            'name' => filled($request->get('name')) ? trim($request->string('name')->value()) : null,
            'kind' => $request->get('kind'),
            'exclude_from_totals' => $request->get('exclude_from_totals') !== null ? $request->boolean('exclude_from_totals') : null,
        ], fn ($value) => $value !== null);

        foreach (self::CLEARABLE as $field) {
            if (array_key_exists($field, $arguments)) {
                $value = $arguments[$field];
                $changes[$field] = $value === null ? null : ($field === 'credit_limit' ? round((float) $value, 3) : (int) $value);
            }
        }

        $add = array_map('strval', $request->get('add_numbers') ?? []);
        $remove = array_map('strval', $request->get('remove_numbers') ?? []);
        $current = array_map('strval', $account->numbers ?? []);

        if (($missing = array_values(array_diff($remove, $current))) !== []) {
            throw ValidationException::withMessages([
                'remove_numbers' => implode(', ', $missing) . (count($missing) === 1 ? ' isn\'t' : ' aren\'t') . " on {$account->name}.",
            ]);
        }

        if ($add !== [] || $remove !== []) {
            $changes['numbers'] = array_values(array_diff(array_unique([...$current, ...$add]), $remove));
        }

        if ($changes === []) {
            throw ValidationException::withMessages(['id' => 'Give at least one of name, kind, add_numbers, remove_numbers, credit_limit, statement_day, due_day or exclude_from_totals to change.']);
        }

        // B6: a card's limit or the account's kind can remake, change or remove its own SMS checks (AccountService::update()
        // re-reads them); read them before so undo can put them back exactly
        $rereads = array_key_exists('credit_limit', $changes) || array_key_exists('kind', $changes);

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($account, $changes, $rereads) {
            $before = Account::query()->lockForUpdate()->findOrFail($account->id)->getAttributes();
            $checksBefore = $rereads ? $this->smsChecksOfAccount($account->id) : null;
            $updated = $this->accounts->update($account->id, $changes);
            $change->updated($updated, $before);

            if ($checksBefore !== null) {
                $this->recordAccountChecks($change, $checksBefore, $account->id);
            }

            return [
                'account' => $updated,
                'summary' => array_keys($changes) === ['name'] && $updated->name !== $account->name
                    ? "Renamed the account {$account->name} to {$updated->name}"
                    : "Changed the account {$account->name}",
                'group' => $change->group(),
            ];
        });

        $added = array_values(array_diff($add, $current));

        return $this->answer(array_filter([
            'account' => $this->accountRow($result['account']),
            'changed' => $result['group'] !== null,
            'earlier_transactions' => $this->earlier($result['account'], $added),
            'change' => $this->change($result['group'], $result['summary']),
        ], fn ($value) => $value !== null));
    }
}
