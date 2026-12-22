<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\LookupService;
use App\Domains\Currency\Services\ExchangeRates;
use App\Domains\Category\Models\Category;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('balance')]
#[Title('Balance now')]
#[Description(
    'What there is in total right now, all time rather than for a period: net worth, cash, savings, investments, everything one category or brand adds up to, or one account\'s balance. '
    . 'Once the owner has an account that counts toward net worth, the four come from the accounts (net worth: what they hold less what is owed on cards and loans; cash: current and cash accounts; savings: savings accounts; investments: investment accounts), '
    . 'and until then from the categories (net worth: income less spending; cash: also less savings and investment; savings and investments: what went to those categories); `from` in the result says which. '
    . 'An account\'s balance is as its bank shows it: what it holds, or for a card or a loan what\'s owed (is_debt says which), in the '
    . 'account\'s own currency (account_currency), with balance_main, the same in the owner\'s main currency at today\'s rate (null when '
    . 'that currency has no rate yet). Net worth and the other totals are in the main currency, each account at today\'s rate. '
    . 'With the change since the month started, and the balance at the end of each of the last 12 months (this month\'s is today\'s).'
)]
#[IsReadOnly]
class Balance extends AskTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(array_keys(LookupService::BALANCES))
                ->description('Which balance, net_worth by default. Ignored when an account, category or brand is given.'),
            'account' => $schema->string()->description('An account\'s name or id (list_accounts), for that account\'s balance. Category and brand are ignored with it.'),
            'category' => $schema->string()->description('A category name.'),
            'brand' => $schema->string()->description('A brand (merchant) name.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $kinds = array_keys(LookupService::BALANCES);
        $request->validate(['kind' => ['nullable', Rule::in($kinds)]], ['kind' => 'The kind is one of ' . implode(', ', $kinds) . '.']);

        $account = $this->accountFilter($request);

        if ($account === self::NO_ACCOUNT) {
            throw ValidationException::withMessages(['account' => 'Give one account by its name or id (list_accounts).']);
        }

        if ($account !== null) {
            $balance = $this->lookup->accountBalanceOf($account);
            $rate = app(ExchangeRates::class)->rate((string) $account->currency, now());

            return $this->answer([
                'account' => $account->name,
                'is_debt' => $account->isDebt(),
                'account_currency' => $account->currency,
                // Month ends and the change are in the account's own currency too
                'balance' => $balance['total'],
                'balance_main' => $rate === null ? null : round($balance['total'] * $rate, 2),
                'change_this_month' => $this->lookup->describe($this->lookup->comparison($balance['total'], $balance['month_start'], 'than at the start of ' . now()->format('F'))),
                'month_ends' => $this->monthEnds($balance['points']),
            ]);
        }

        $kind = $request->string('kind')->value() ?: 'net_worth';
        $category = $this->category($request);
        $brand = $this->brand($request);
        $balance = $this->lookup->balance($kind, $category, $brand);

        // How it moved this month means something for money kept, not for spending that only ever adds up
        $type = $brand?->category?->type ?? $category?->type;
        $kept = ($brand ?? $category) === null || in_array($type, [Category::SAVINGS, Category::INVESTMENT], true);
        $comparison = $kept ? $this->lookup->comparison($balance['total'], $balance['month_start'], 'than at the start of ' . now()->format('F')) : null;

        return $this->answer([
            // With no category or brand, `from` says whether this came from the accounts or the category formulas
            ...(($brand ?? $category) ? $this->subject(null, $category, $brand) : ['kind' => $kind, 'from' => $balance['from']]),
            'balance' => $balance['total'],
            'change_this_month' => $this->lookup->describe($comparison),
            'month_ends' => $this->monthEnds($balance['points']),
        ]);
    }

    /**
     * The points run month by month up to this one.
     *
     * @param  array<int, array{label: string, value: float}>  $points
     * @return array<int, array{month: string, balance: float}>
     */
    private function monthEnds(array $points): array
    {
        $months = count($points);

        return array_map(fn (array $point, int $i) => [
            'month' => now()->startOfMonth()->subMonthsNoOverflow($months - 1 - $i)->format('Y-m'),
            'balance' => $point['value'],
        ], $points, array_keys($points));
    }
}
