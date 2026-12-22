<?php

namespace App\Domains\Transaction\Models;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Services\AccountMatcher;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Currency\Services\ExchangeRates;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transfer\Models\Transfer;
use App\Domains\Transfer\Services\TransferService;
use App\Models\SmsTemplate;
use Database\Factories\TransactionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Factories\Factory;
use App\Domains\Category\Models\Category;
use Carbon\Carbon;

class Transaction extends Model
{
    use HasFactory;

    // Which way the money moved on its account: the bank's fact, which balances read. Spending and income
    // still come from the brand's category.
    public const OUT = 'out';
    public const IN = 'in';

    // A transfer leg (one side of money moving between two of the owner's accounts) has no brand, so no total
    // by category ever sees it; its direction says which way it went
    public const STANDARD = 'standard';
    public const TRANSFER = 'transfer';

    // What a leg's transfer is drawn from: the transfer it's on, its other leg and that leg's account
    public const TRANSFER_RELATIONS = ['transferAsOut.inTransaction.account', 'transferAsIn.outTransaction.account'];

    // created_at is the transaction's date, from the SMS or the form
    protected $fillable = ['amount', 'brand_id', 'note', 'created_at', 'account_id', 'direction', 'kind'];

    // The columns' own defaults, held by a new model too, so what it was made with is what was stored
    protected $attributes = [
        'direction' => self::OUT,
        'kind' => self::STANDARD,
    ];

    /**
     * base_amount (the amount in the main currency, which every total adds up) is written on every save that makes
     * a transaction or changes its amount, account or day: the amount itself on no account or one in the main
     * currency, else at the day's rate (ExchangeRates). Writes that skip model events call ExchangeRates::refresh().
     */
    protected static function booted(): void
    {
        static::saving(function (Transaction $transaction) {
            if (! $transaction->exists || $transaction->base_amount === null || $transaction->isDirty(['amount', 'account_id', 'created_at'])) {
                $transaction->base_amount = app(ExchangeRates::class)->baseAmountOf($transaction);
            }
        });
    }

    /**
     * Create a new factory instance for the model.
     */
    protected static function newFactory(): Factory
    {
        return TransactionFactory::new();
    }

    protected $casts = [
        // A decimal column comes back from MySQL as a string; JSON and arithmetic want a number
        'amount' => 'float',
        // The amount in the main currency; null only while its account's currency has no rate at all
        'base_amount' => 'float',
        'meta' => 'array',
    ];

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    // The transfer this leg leaves from
    public function transferAsOut(): HasOne
    {
        return $this->hasOne(Transfer::class, 'out_transaction_id');
    }

    // The transfer this leg arrives on
    public function transferAsIn(): HasOne
    {
        return $this->hasOne(Transfer::class, 'in_transaction_id');
    }

    public function isLeg(): bool
    {
        return $this->kind === self::TRANSFER;
    }

    /**
     * The transfer a leg is on, or null while it waits for its other side (or for a standard transaction). Reads
     * the relations TRANSFER_RELATIONS loads, loading them for this one transaction when a caller didn't.
     */
    public function linkedTransfer(): ?Transfer
    {
        if (! $this->isLeg()) {
            return null;
        }

        $this->loadMissing(self::TRANSFER_RELATIONS);

        return $this->direction === self::OUT
            ? ($this->transferAsOut ?? $this->transferAsIn)
            : ($this->transferAsIn ?? $this->transferAsOut);
    }

    /**
     * Loads what each leg's transfer is drawn from (and its own account), on the legs only: a fixed number of
     * queries however many there are, and none for a list without legs.
     *
     * @param  iterable<int, Transaction>  $transactions
     */
    public static function loadTransfers(iterable $transactions): void
    {
        $legs = new EloquentCollection(collect($transactions)->filter(fn (Transaction $transaction) => $transaction->isLeg())->values()->all());

        if ($legs->isNotEmpty()) {
            $legs->loadMissing(['account', ...self::TRANSFER_RELATIONS]);
        }
    }

    /**
     * Lists show a transfer once: a linked in-leg is left out, its out-leg standing for both. Waiting and
     * one-sided legs show as themselves. In the query, so pagination counts stay right.
     */
    public function scopeOneRowPerTransfer(Builder $query): Builder
    {
        return $query->whereNotExists(fn ($transfers) => $transfers
            ->selectRaw('1')
            ->from('transfers')
            ->whereColumn('transfers.in_transaction_id', 'transactions.id')
            ->whereNotNull('transfers.out_transaction_id'));
    }

    /**
     * The direction a transaction takes when nothing says otherwise: money in for an income brand, out for the rest.
     */
    public static function directionFor(?string $categoryType): string
    {
        return $categoryType === Category::INCOME ? self::IN : self::OUT;
    }

    /**
     * How a transaction is actually stored: money the "wrong" way for its brand's kind (Income at an expense,
     * savings or investment brand, or the mirror, money out at an income brand) is a refund or a correction,
     * kept negative in that category instead — so the category's total (a budget, the day header) nets it
     * against the rest, rather than counting it twice over (B5). The account's own balance reads the same
     * either way (direction × amount), so this never moves money on the account, only how it's categorized.
     *
     * @return array{0: float, 1: string}
     */
    public static function shape(float $amount, string $direction, ?string $categoryType): array
    {
        if ($categoryType !== null && $direction !== self::directionFor($categoryType)) {
            return [-abs($amount), self::directionFor($categoryType)];
        }

        return [abs($amount), $direction];
    }

    /**
     * The money's real direction (in or out), undoing shape()'s mirroring: direction and a negative amount
     * disagreeing means the stored "wrong way" direction is actually its opposite in real life.
     */
    public function movesIn(): bool
    {
        return ($this->direction === self::IN) !== ($this->amount < 0);
    }

    // The SMS it was read from, if it was (a synced or pasted message points at the transaction it made)
    public function sms(): HasOne
    {
        return $this->hasOne(Sms::class);
    }

    public function scopeExpenses($query)
    {
        return $query->whereHas('brand.category', function ($query) {
            return $query->where('type', Category::EXPENSES);
        });
    }

    public function scopeIncome($query)
    {
        return $query->whereHas('brand.category', function ($query) {
            return $query->where('type', Category::INCOME);
        });
    }

    public function scopeSavings($query)
    {
        return $query->whereHas('brand.category', function ($query) {
            return $query->where('type', Category::SAVINGS);
        });
    }

    public function scopeInvestment($query)
    {
        return $query->whereHas('brand.category', function ($query) {
            return $query->where('type', Category::INVESTMENT);
        });
    }

    /**
     * The transaction an SMS describes, on the account its card or account number (or its sender) points at,
     * in the direction its template gives (money out unless the template says in). A refund template's money is
     * shaped like a refund typed by hand (shape()): negative at a spending brand, so it lowers that brand's
     * spending rather than adding to it; a brand without a category yet counts as a spending one, so the refund
     * still nets once the owner gives it one. Any other message is stored exactly as the bank wrote it.
     */
    public static function tryCreateFromSms($sms, ?SmsTemplate $template = null)
    {
        // A move between the owner's own accounts: a leg, no brand needed (TransferService)
        if ($template?->transfer() !== null) {
            return app(TransferService::class)->legFromSms($sms, $template);
        }

        $data = $sms->meta['data'] ?? [];
        $brandFromSms = $data['brand'] ?? null;
        $amount = static::amountFromSms($data);

        if(! $brandFromSms || $amount === null) {
            return;
        }

        $brand = app(BrandMatcher::class)->matchOrCreate($brandFromSms);

        $account = app(AccountMatcher::class)->forSms($data, $sms->sender);
        $direction = $template?->direction() ?? self::OUT;

        if ($template?->refund()) {
            [$amount, $direction] = self::shape($amount, $direction, $brand->category?->type ?? Category::EXPENSES);
        }

        return static::create([
            'amount' => $amount,
            'brand_id' => $brand->id,
            'created_at' => static::momentFromSms($data),
            'account_id' => $account?->id,
            'direction' => $direction,
        ]);
    }

    /**
     * The amount an SMS's parsed data gives ("1,850.00" is 1850), or null without one.
     *
     * @param  array<string, mixed>  $data
     */
    public static function amountFromSms(array $data): ?float
    {
        $amount = $data['amount'] ?? null;

        return $amount ? (float) filter_var($amount, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION) : null;
    }

    /**
     * When an SMS's parsed data says it happened: its date (and time), else now.
     *
     * @param  array<string, mixed>  $data
     */
    public static function momentFromSms(array $data): Carbon
    {
        $datetime = $data['datetime'] ?? null;

        return $datetime ? Carbon::parse($datetime) : now();
    }
}

