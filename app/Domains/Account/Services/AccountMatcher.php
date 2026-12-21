<?php

namespace App\Domains\Account\Services;

use App\Domains\Account\Models\Account;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds the account an SMS belongs to. One instance serves a request or a queue job (it's a scoped binding,
 * like BrandMatcher), so a sync of many messages reads the accounts once. Any account saved or deleted drops
 * the list (see AppServiceProvider).
 */
class AccountMatcher
{
    // A sender's messages of this many days back say which account a message without a number belongs to
    public const SENDER_DAYS = 90;

    // Account numbers are this long; a shorter run of digits ("-02" at the end of an IBAN-like number) is no number
    public const MIN_DIGITS = 3;
    public const MAX_DIGITS = 6;

    private ?Collection $accounts = null;

    /** @var ?array<string, int> number => account id */
    private ?array $numbers = null;

    /** @var array<string, ?int> sender => the account all its recent messages landed on */
    private array $senders = [];

    /**
     * The account an SMS's parsed data points at: the last run of digits in its {account}, then its {card},
     * matched against the accounts' numbers ({account} wins when the two point at different accounts). With no
     * number in it, the account every recent message from the same sender landed on, if they all landed on one.
     * A number no account has gives none.
     *
     * @param  array<string, mixed>  $data
     */
    public function forSms(array $data, ?string $sender = null): ?Account
    {
        $owner = self::ownerOf($data, $this->numbers());

        if ($owner !== null) {
            return $this->accounts()->find($owner);
        }

        if (self::hasNumber($data) || $sender === null || trim($sender) === '') {
            return null;
        }

        if (! array_key_exists($sender, $this->senders)) {
            $this->senders[$sender] = $this->senderAccount($sender);
        }

        $accountId = $this->senders[$sender];

        return $accountId === null ? null : $this->accounts()->find($accountId);
    }

    /**
     * The number an SMS names that no account has, for Needs you to ask about once.
     *
     * @param  array<string, mixed>  $data
     */
    public function unknownNumber(array $data): ?string
    {
        if (self::ownerOf($data, $this->numbers()) !== null) {
            return null;
        }

        return self::digitsOf($data['account'] ?? null) ?? self::digitsOf($data['card'] ?? null);
    }

    public function forget(): void
    {
        $this->accounts = null;
        $this->numbers = null;
        $this->senders = [];
    }

    /**
     * The account id an SMS's numbers point at among $numbers (number => account id): its {account} first, then its {card}.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, int>  $numbers
     */
    public static function ownerOf(array $data, array $numbers): ?int
    {
        foreach (['account', 'card'] as $key) {
            $digits = self::digitsOf($data[$key] ?? null);

            if ($digits !== null && ($owner = self::match($digits, $numbers)) !== null) {
                return $owner;
            }
        }

        return null;
    }

    /**
     * The last run of digits in an SMS value ("Debit Card ending 4821" → 4821, "XXX9076" → 9076), or null when
     * there's none long enough to be a number.
     */
    public static function digitsOf(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        if (! preg_match_all('/\d+/', (string) $value, $runs) || $runs[0] === []) {
            return null;
        }

        $digits = end($runs[0]);

        return strlen($digits) >= self::MIN_DIGITS ? $digits : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function hasNumber(array $data): bool
    {
        return self::digitsOf($data['account'] ?? null) !== null || self::digitsOf($data['card'] ?? null) !== null;
    }

    /**
     * The account whose number the digits end with; the longest such number wins.
     *
     * @param  array<string, int>  $numbers
     */
    private static function match(string $digits, array $numbers): ?int
    {
        $best = null;
        $bestLength = 0;

        foreach ($numbers as $number => $accountId) {
            $number = (string) $number;
            $length = strlen($number);

            if ($length > $bestLength && $length <= strlen($digits) && str_ends_with($digits, $number)) {
                $best = $accountId;
                $bestLength = $length;
            }
        }

        return $best;
    }

    private function accounts(): Collection
    {
        return $this->accounts ??= Account::query()->orderBy('id')->get();
    }

    /**
     * @return array<string, int>
     */
    private function numbers(): array
    {
        if ($this->numbers !== null) {
            return $this->numbers;
        }

        $numbers = [];

        foreach ($this->accounts() as $account) {
            foreach ($account->numbers ?? [] as $number) {
                $numbers[(string) $number] ??= $account->id;
            }
        }

        return $this->numbers = $numbers;
    }

    /**
     * The one account the sender's messages of the last 90 days landed on, among those that landed on one.
     */
    private function senderAccount(string $sender): ?int
    {
        $accountIds = DB::table('sms')
            ->join('transactions', 'transactions.id', '=', 'sms.transaction_id')
            ->where('sms.sender', $sender)
            ->where('sms.received_at', '>=', now()->subDays(self::SENDER_DAYS))
            ->whereNotNull('transactions.account_id')
            ->distinct()
            ->limit(2)
            ->pluck('transactions.account_id');

        return $accountIds->count() === 1 ? (int) $accountIds->first() : null;
    }
}
