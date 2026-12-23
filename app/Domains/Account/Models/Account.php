<?php

namespace App\Domains\Account\Models;

use App\Domains\Currency\Services\ExchangeRates;
use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use Database\Factories\AccountFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Somewhere money sits or is owed. Balances are worked out by the Ledger from balance checks and the
 * transactions on the account, asset-style: a debt (a card or a loan) is negative there, and shown() flips it to what's owed.
 */
class Account extends Model
{
    use HasFactory;

    public const CURRENT = 'current';
    public const SAVINGS = 'savings';
    public const CASH = 'cash';
    public const CREDIT_CARD = 'credit_card';
    public const INVESTMENT = 'investment';
    public const PROPERTY = 'property';
    // Money that's yours but isn't cash or an investment: fees paid ahead, a deposit, money lent to someone. It counts in
    // net worth only, never in cash, savings or investments, and money moved into it is never "saved" (Ledger)
    public const OTHER = 'other';
    public const LOAN = 'loan';

    public const KINDS = [self::CURRENT, self::SAVINGS, self::CASH, self::CREDIT_CARD, self::INVESTMENT, self::PROPERTY, self::OTHER, self::LOAN];

    public const DEBTS = [self::CREDIT_CARD, self::LOAN];

    // Their checks are valuations, typed by hand (no bank writes their balance in an SMS): a change between two is the
    // value moving, a market's or what's left of fees paid ahead, never a gap. Every kind not COMPARED
    public const VALUED_BY_HAND = [self::INVESTMENT, self::PROPERTY, self::OTHER, self::LOAN];

    // Their checks are compared with their transactions: a difference is a gap (Ledger::gaps())
    public const COMPARED = [self::CURRENT, self::SAVINGS, self::CASH, self::CREDIT_CARD];

    // A card's payment shows as due this many days before its due date
    public const DUE_SOON_DAYS = 5;

    // Each group's kinds, in the order accounts are listed: what's held, then what's owed (loans)
    public const GROUPS = [
        'cash' => [self::CURRENT, self::SAVINGS, self::CASH],
        'cards' => [self::CREDIT_CARD],
        'investments' => [self::INVESTMENT],
        'property' => [self::PROPERTY],
        'other' => [self::OTHER],
        'loans' => [self::LOAN],
    ];

    public const GROUP_LABELS = [
        'cash' => 'Cash and bank',
        'cards' => 'Cards',
        'investments' => 'Investments',
        'property' => 'Property',
        'other' => 'Other assets',
        'loans' => 'Loans',
    ];

    // A kind in words, where its key won't do ("Everyday (current)", "Rent deposit (other asset)")
    public const KIND_WORDS = [
        self::CURRENT => 'current',
        self::SAVINGS => 'savings',
        self::CASH => 'cash',
        self::CREDIT_CARD => 'credit card',
        self::INVESTMENT => 'investment',
        self::PROPERTY => 'property',
        self::OTHER => 'other asset',
        self::LOAN => 'loan',
    ];

    protected $fillable = [
        'name', 'kind', 'currency', 'numbers', 'credit_limit', 'statement_day', 'due_day',
        'exclude_from_totals', 'closed_on', 'position',
    ];

    // The columns' own defaults, held by a new model too
    protected $attributes = [
        'exclude_from_totals' => false,
        'position' => 0,
    ];

    protected $casts = [
        'numbers' => 'array',
        // A decimal column comes back from MySQL as a string; JSON and arithmetic want a number
        'credit_limit' => 'float',
        'statement_day' => 'integer',
        'due_day' => 'integer',
        'exclude_from_totals' => 'boolean',
        'closed_on' => 'date',
        'position' => 'integer',
    ];

    // Set by the Ledger, which works out every account's balance at once (Ledger::withBalances())
    private ?float $balance = null;
    private bool $hasChecks = false;
    // ...and its currency's rate on that day, one unit in the main currency (null with no rate at all)
    private ?float $rate = null;
    private bool $priced = false;

    protected static function newFactory(): AccountFactory
    {
        return AccountFactory::new();
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function checks(): HasMany
    {
        return $this->hasMany(BalanceCheck::class);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('closed_on');
    }

    /**
     * The accounts net worth adds up at $at (now without it): not left out of totals, and not closed by then.
     * A closed account still counts in the months before it closed.
     */
    public function scopeCounted(Builder $query, ?Carbon $at = null): Builder
    {
        $query->where('exclude_from_totals', false);

        return $at === null
            ? $query->whereNull('closed_on')
            : $query->where(fn (Builder $query) => $query->whereNull('closed_on')->orWhereDate('closed_on', '>', $at->toDateString()));
    }

    public static function isDebtKind(string $kind): bool
    {
        return in_array($kind, self::DEBTS, true);
    }

    public static function groupOf(string $kind): string
    {
        foreach (self::GROUPS as $group => $kinds) {
            if (in_array($kind, $kinds, true)) {
                return $group;
            }
        }

        return 'cash';
    }

    public function isDebt(): bool
    {
        return self::isDebtKind($this->kind);
    }

    public function isValuedByHand(): bool
    {
        return in_array($this->kind, self::VALUED_BY_HAND, true);
    }

    public function group(): string
    {
        return self::groupOf($this->kind);
    }

    // Whether its checks are compared with its transactions, so a difference is a gap
    public function isCompared(): bool
    {
        return in_array($this->kind, self::COMPARED, true);
    }

    /**
     * A card's latest statement date on or before $today: this month's statement day, or last month's (a day the
     * month doesn't have is its last day). Null for an account without a statement day and a due day.
     */
    public function statementDate(Carbon $today): ?Carbon
    {
        if ($this->kind !== self::CREDIT_CARD || $this->statement_day === null || $this->due_day === null) {
            return null;
        }

        $statement = self::dayOf($today->copy()->startOfMonth(), $this->statement_day);

        return $statement->gt($today->copy()->startOfDay())
            ? self::dayOf($today->copy()->startOfMonth()->subMonthNoOverflow(), $this->statement_day)
            : $statement;
    }

    /**
     * The first due day after a statement date (a day the month doesn't have is its last day).
     */
    public function dueDateAfter(Carbon $statement): Carbon
    {
        $due = self::dayOf($statement->copy()->startOfMonth(), (int) $this->due_day);

        return $due->gt($statement) ? $due : self::dayOf($statement->copy()->startOfMonth()->addMonthNoOverflow(), (int) $this->due_day);
    }

    // The $day of $month, or its last day when it has fewer
    private static function dayOf(Carbon $month, int $day): Carbon
    {
        return $month->copy()->day(min(max($day, 1), $month->daysInMonth))->startOfDay();
    }

    public function isClosed(): bool
    {
        return $this->closed_on !== null;
    }

    public function setBalance(float $balance, bool $hasChecks): void
    {
        $this->balance = $balance;
        $this->hasChecks = $hasChecks;
    }

    public function setRate(?float $rate): void
    {
        $this->rate = $rate;
        $this->priced = true;
    }

    public function isInMainCurrency(): bool
    {
        return strtoupper((string) $this->currency) === ExchangeRates::main();
    }

    /**
     * One unit of its currency in the main currency, on the day its balance was read: 1 in the main currency, null
     * while its currency has no rate at all.
     */
    public function rate(): ?float
    {
        if ($this->isInMainCurrency()) {
            return 1.0;
        }

        return $this->priced ? $this->rate : throw new LogicException('Load accounts through Ledger::withBalances(), which reads their rates.');
    }

    /**
     * balance() in the main currency, at its rate: what it adds to net worth there. Null with no rate at all, so it's
     * left out rather than counted one for one.
     */
    public function balanceMain(): ?float
    {
        $rate = $this->rate();

        return $rate === null ? null : round($this->balance() * $rate, 3) + 0.0;
    }

    /**
     * shown() in the main currency: held, or owed for a debt. Null with no rate at all.
     */
    public function shownMain(): ?float
    {
        $main = $this->balanceMain();

        return $main === null ? null : $this->toShown($main);
    }

    /**
     * What the account adds to net worth: held for assets, negative for debts.
     */
    public function balance(): float
    {
        return $this->balance ?? throw new LogicException('Load accounts through Ledger::withBalances(), which works out their balances.');
    }

    /**
     * What the screen shows: held for assets, owed (positive) for debts.
     */
    public function shown(): float
    {
        return $this->toShown($this->balance());
    }

    public function hasChecks(): bool
    {
        $this->balance();

        return $this->hasChecks;
    }

    // Asset-style to shown, and back: a debt is owed what it's below zero
    public function toShown(float $balance): float
    {
        return $this->isDebt() ? -$balance + 0.0 : $balance;
    }

    public function fromShown(float $shown): float
    {
        return $this->isDebt() ? -$shown + 0.0 : $shown;
    }

    /**
     * A card's limit less what's owed, for a card with a limit.
     */
    public function available(): ?float
    {
        if ($this->kind !== self::CREDIT_CARD || $this->credit_limit === null) {
            return null;
        }

        return round($this->credit_limit - $this->shown(), 3) + 0.0;
    }
}
