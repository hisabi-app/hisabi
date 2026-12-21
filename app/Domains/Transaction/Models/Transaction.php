<?php

namespace App\Domains\Transaction\Models;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Services\AccountMatcher;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Sms\Models\Sms;
use App\Models\SmsTemplate;
use Database\Factories\TransactionFactory;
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

    public const STANDARD = 'standard';
    public const TRANSFER = 'transfer';

    // created_at is the transaction's date, from the SMS or the form
    protected $fillable = ['amount', 'brand_id', 'note', 'created_at', 'account_id', 'direction', 'kind'];

    // The columns' own defaults, held by a new model too, so what it was made with is what was stored
    protected $attributes = [
        'direction' => self::OUT,
        'kind' => self::STANDARD,
    ];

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

    /**
     * The direction a transaction takes when nothing says otherwise: money in for an income brand, out for the rest.
     */
    public static function directionFor(?string $categoryType): string
    {
        return $categoryType === Category::INCOME ? self::IN : self::OUT;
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
     * in the direction its template gives (money out unless the template says in).
     */
    public static function tryCreateFromSms($sms, ?SmsTemplate $template = null)
    {
        $brandFromSms = $sms->meta['data']['brand'] ?? null;
        $amountFromSms = $sms->meta['data']['amount'] ?? null;
        $transactionDatetimeFromSMS = $sms->meta['data']['datetime'] ?? null;

        if(! $brandFromSms || ! $amountFromSms) {
            return;
        }

        $brand = app(BrandMatcher::class)->matchOrCreate($brandFromSms);

        $amount = (float) filter_var($amountFromSms, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
        $transactionDatetime = $transactionDatetimeFromSMS ? Carbon::parse($transactionDatetimeFromSMS) : now();

        $account = app(AccountMatcher::class)->forSms($sms->meta['data'] ?? [], $sms->sender);

        return static::create([
            'amount' => $amount,
            'brand_id' => $brand->id,
            'created_at' => $transactionDatetime,
            'account_id' => $account?->id,
            'direction' => $template?->direction() ?? self::OUT,
        ]);
    }
}

