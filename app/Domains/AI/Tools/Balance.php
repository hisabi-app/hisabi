<?php

namespace App\Domains\AI\Tools;

use App\Domains\Account\Models\Account;
use App\Domains\AI\AnswerCards;
use App\Domains\AI\Services\LookupService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

class Balance extends LookupTool
{
    public const LABELS = [
        'net_worth' => 'Net worth',
        'cash' => 'Cash',
        'savings' => 'Savings',
        'investment' => 'Investments',
    ];

    public function description(): Stringable|string
    {
        return 'What there is in total right now, all time rather than for a period: net worth, cash, savings, investments, everything one category or brand adds up to, or one account\'s balance (what it holds, or what\'s owed on a card or a loan). '
            . 'Once the owner has an account that counts toward net worth, the four come from the accounts (net worth: what they hold less what is owed on cards and loans; cash: current and cash accounts; savings: savings accounts; investments: investment accounts), '
            . 'and until then from the categories (net worth: income less spending; cash: also less savings and investment; savings and investments: what went to those categories); `from` in the result says which. '
            . 'With the change since the month started and where it stood at the end of each of the last 12 months. Stages a card with the balance and its line.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(array_keys(LookupService::BALANCES))->description('Which balance; ignored when an account, category or brand is given.'),
            'account' => $schema->string()->description('An account name, for that account\'s balance.'),
            'category' => $schema->string()->description('A category name.'),
            'brand' => $schema->string()->description('A brand name.'),
        ];
    }

    public function handle(Request $request): Stringable|string
    {
        if (filled($request['account'] ?? null)) {
            $account = $this->account($request);

            return is_string($account) ? $account : $this->json(self::stageAccount($this->lookup, $this->cards, $account));
        }

        $category = $this->category($request);
        $brand = $this->brand($request);

        foreach ([$category, $brand] as $problem) {
            if (is_string($problem)) {
                return $problem;
            }
        }

        $kind = array_key_exists($request['kind'] ?? '', LookupService::BALANCES) ? $request['kind'] : 'net_worth';
        return $this->json(self::stage($this->lookup, $this->cards, $kind, $category, $brand));
    }

    /**
     * Work out one account's balance, as its bank shows it, and stage its card.
     *
     * @return array{card: ?string, account: string, owed: bool, balance: float, change_this_month: ?string, month_ends: array<int, array{label: string, value: float}>}
     */
    public static function stageAccount(LookupService $lookup, AnswerCards $cards, Account $account): array
    {
        $balance = $lookup->accountBalanceOf($account);
        $comparison = $lookup->comparison($balance['total'], $balance['month_start'], 'than at the start of ' . now()->format('F'));

        $card = $balance['total'] != 0 || $balance['month_start'] != 0
            ? $cards->add(AnswerCards::TREND, [
                // An account in another currency says so: its line is in that currency
                'label' => ($account->isDebt() ? "Owed on {$account->name}" : $account->name) . ($account->isInMainCurrency() ? '' : " ({$account->currency})"),
                'total' => $balance['total'],
                'comparison' => $comparison,
                'points' => $balance['points'],
                'running' => true,
                // So AmountCard shows the account's own currency instead of assuming the app's
                'currency' => $account->isInMainCurrency() ? null : $account->currency,
            ])
            : null;

        return [
            'card' => $card,
            'account' => $account->name,
            'owed' => $account->isDebt(),
            // The balance, the change and the month ends are in the account's own currency
            'currency' => $account->currency,
            'balance' => $balance['total'],
            'change_this_month' => $lookup->describe($comparison),
            'month_ends' => $balance['points'],
        ];
    }

    /**
     * Work out a balance and stage its card (the glance prepares savings and investments this way too).
     *
     * @return array{card: ?string, balance: float, change_this_month: ?string, month_ends: array<int, array{label: string, value: float}>, from: ?string}
     */
    public static function stage(LookupService $lookup, AnswerCards $cards, string $kind, ?Category $category = null, ?Brand $brand = null): array
    {
        $balance = $lookup->balance($kind, $category, $brand);
        $subject = $brand ?? $category;
        $type = $brand?->category?->type ?? $category?->type;

        $label = match (true) {
            $subject === null => self::LABELS[$kind],
            $type === Category::EXPENSES => 'Spent on ' . $subject->name . ', all time',
            $type === Category::INCOME => $subject->name . ', all time',
            default => $subject->name,
        };
        // How it moved this month means something for money kept, not for spending that only ever adds up
        $kept = $subject === null || in_array($type, [Category::SAVINGS, Category::INVESTMENT], true);
        $comparison = $kept ? $lookup->comparison($balance['total'], $balance['month_start'], 'than at the start of ' . now()->format('F')) : null;

        $card = $balance['total'] != 0 || $balance['month_start'] != 0
            ? $cards->add(AnswerCards::TREND, [
                'label' => $label,
                'total' => $balance['total'],
                'comparison' => $comparison,
                'points' => $balance['points'],
                'running' => true,
            ])
            : null;

        return [
            'card' => $card,
            'balance' => $balance['total'],
            'change_this_month' => $lookup->describe($comparison),
            'month_ends' => $balance['points'],
            'from' => $balance['from'],
        ];
    }
}
