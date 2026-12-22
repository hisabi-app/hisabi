<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Services\AccountService;
use App\Domains\AI\Mcp\Tools\Concerns\DescribesAccounts;
use App\Domains\AI\Services\ChangeLog;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

/**
 * What the account tools (create_account, update_account, close_account, add_balance_check, delete_account) share:
 * an account given by id or name, its fields in the tools' words, and a balance's day and time. Writes go through
 * AccountService, as the app's own do.
 */
abstract class AccountTool extends WriteTool
{
    use DescribesAccounts;

    // Fits balance_checks.balance and accounts.credit_limit, decimal(15,3)
    public const MAX_AMOUNT = 999999999999;

    public function __construct(ChangeLog $changes, protected readonly AccountService $accounts)
    {
        parent::__construct($changes);
    }

    /**
     * The account given by id, or else by name (or id) as account.
     */
    protected function accountFrom(Request $request): Account
    {
        $request->validate(['id' => ['nullable', 'integer', 'min:1']], [
            'id.integer' => 'The id is a whole number, from list_accounts.',
            'id.min' => 'The id is a whole number, from list_accounts.',
        ]);

        if (filled($request->get('id'))) {
            $id = (int) $request->get('id');

            return Account::query()->find($id)
                ?? throw ValidationException::withMessages(['id' => "No account has id {$id}. list_accounts gives the ids."]);
        }

        return $this->accountNamed($request->get('account'));
    }

    /**
     * @return array<string, mixed>
     */
    protected function whichSchema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The account\'s id, from list_accounts. Or give account instead.'),
            'account' => $schema->string()->description('The account\'s name, when no id is given.'),
        ];
    }

    /**
     * A balance as its bank shows it, and the day (and optionally the time) it was true: the check sits at that time,
     * or at the end of the day without one, after every transaction that day.
     *
     * @return array<string, mixed>
     */
    protected function balanceSchema(JsonSchema $schema, bool $required): array
    {
        $balance = $schema->number()->description('The balance as the bank shows it: what the account holds, or for a card or a loan what\'s owed (a positive number).');
        $on = $schema->string()->description('The day the balance was true, YYYY-MM-DD, in the owner\'s local calendar' . ($required ? '' : '; required with balance') . '. Not in the future.');

        return [
            'balance' => $required ? $balance->required() : $balance,
            'on' => $required ? $on->required() : $on,
            'time' => $schema->string()->description('The owner\'s local time the balance was seen, HH:MM, when it was today: transactions after it then still count. Without it, the balance stands at the end of the day.'),
        ];
    }

    /**
     * The balance, day and time given ($required, or only with a balance), validated: the day not in the future.
     *
     * @return array{balance: ?float, on: ?string, time: ?string}
     */
    protected function balanceFrom(Request $request, bool $required): array
    {
        $request->validate([
            'balance' => [$required ? 'required' : 'nullable', 'numeric', 'gt:-' . self::MAX_AMOUNT, 'lt:' . self::MAX_AMOUNT],
            'on' => [$required ? 'required' : 'required_with:balance', 'nullable', 'string', 'date_format:Y-m-d'],
            'time' => ['nullable', 'string', 'date_format:H:i'],
        ], [
            'balance.required' => 'Give the balance as the bank shows it, like 12410.5.',
            'balance.numeric' => 'The balance is a number, like 12410.5.',
            'balance.gt' => 'The balance is too large.',
            'balance.lt' => 'The balance is too large.',
            'on.required' => 'Give the day the balance was true, YYYY-MM-DD, in the owner\'s local calendar.',
            'on.required_with' => 'Give the day the balance was true (on), YYYY-MM-DD, in the owner\'s local calendar.',
            'on.date_format' => 'Dates must be YYYY-MM-DD, like 2026-01-31.',
            'time.date_format' => 'The time is HH:MM, like 18:30.',
        ]);

        $on = $this->day($request, 'on');

        return [
            'balance' => filled($request->get('balance')) ? round((float) $request->get('balance'), 3) : null,
            'on' => $on,
            'time' => $on !== null && filled($request->get('time')) ? $request->string('time')->value() . ':00' : null,
        ];
    }

    /**
     * An account's fields, for create_account ($required: name and kind) and update_account.
     *
     * @return array<string, array<int, mixed>>
     */
    protected static function fieldRules(bool $required): array
    {
        $needed = $required ? 'required' : 'nullable';

        return [
            'name' => [$needed, 'string', 'max:60'],
            'kind' => [$needed, 'string', Rule::in(Account::KINDS)],
            'credit_limit' => ['nullable', 'numeric', 'gte:0', 'lt:' . self::MAX_AMOUNT],
            'statement_day' => ['nullable', 'integer', 'between:1,31'],
            'due_day' => ['nullable', 'integer', 'between:1,31'],
            'exclude_from_totals' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Numbers as the account rules take them: digits, 3 to 6 of them (that each is on no other account, AccountService checks).
     *
     * @return array<string, array<int, mixed>>
     */
    protected static function numberRules(string $key): array
    {
        return [
            $key => ['nullable', 'array', 'list', 'max:50'],
            "{$key}.*" => ['regex:/^\d{3,6}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected static function fieldMessages(): array
    {
        $kinds = 'The kind is one of ' . implode(', ', Account::KINDS) . '.';
        $number = 'A card or account number is 3 to 6 digits, as the SMS shows them, like "4821".';

        return [
            'name.required' => 'Give the account a name, like "Everyday".',
            'name.string' => 'The name is text, like "Everyday".',
            'name.max' => 'The name is too long; 60 characters at most.',
            'kind.required' => $kinds,
            'kind.string' => $kinds,
            'kind.in' => $kinds,
            'credit_limit.numeric' => 'The credit limit is a number, like 20000.',
            'credit_limit.gte' => 'The credit limit is a number, like 20000.',
            'credit_limit.lt' => 'The credit limit is too large.',
            'statement_day.integer' => 'The statement day is a day of the month, 1 to 31.',
            'statement_day.between' => 'The statement day is a day of the month, 1 to 31.',
            'due_day.integer' => 'The due day is a day of the month, 1 to 31.',
            'due_day.between' => 'The due day is a day of the month, 1 to 31.',
            'exclude_from_totals.boolean' => 'exclude_from_totals is true or false.',
            '*.array' => 'Give the numbers as a list, like ["4821"].',
            '*.list' => 'Give the numbers as a list, like ["4821"].',
            '*.max' => 'At most 50 numbers.',
            '*.*.regex' => $number,
            'numbers.*.regex' => $number,
            'add_numbers.*.regex' => $number,
            'remove_numbers.*.regex' => $number,
        ];
    }

    // "3 Dec", with the year when it isn't this one
    protected function onDay(string $day): string
    {
        return $this->shortDay(Carbon::createFromFormat('Y-m-d', $day));
    }

    /**
     * How many transactions without an account name the numbers (they stay where they are: the owner puts them on
     * the account from Hisabi), said for the app, or null when none do.
     *
     * @param  array<int, string>  $numbers
     */
    protected function earlier(Account $account, array $numbers): ?array
    {
        if ($numbers === []) {
            return null;
        }

        $past = $this->accounts->pastTransactions($numbers, $account->id);

        return $past['count'] === 0 ? null : [
            'count' => $past['count'],
            'note' => self::counted($past['count'], 'earlier transaction') . ' without an account name these numbers. They stay as they are: '
                . "saving {$account->name} in Hisabi (Edit, then Save) offers to put them on it.",
        ];
    }

    // "1 transaction", "12 transactions"
    protected static function counted(int $count, string $noun): string
    {
        return $count . ' ' . Str::plural($noun, $count);
    }
}
