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
            return $this->mainCurrencyOnly($this->accounts()->find($owner));
        }

        if (self::hasNumber($data) || $sender === null || trim($sender) === '') {
            return null;
        }

        if (! array_key_exists($sender, $this->senders)) {
            $this->senders[$sender] = $this->senderAccount($sender);
        }

        $accountId = $this->senders[$sender];

        return $accountId === null ? null : $this->mainCurrencyOnly($this->accounts()->find($accountId));
    }

    /**
     * B5: an SMS is always written in the main currency, so a bank message can never really belong to an account
     * in another one — matching it there would read its amount (and any balance it carries) 3.67x (or whatever the
     * rate is) over. Kept off such an account whether found by number or by the sender fallback.
     */
    private function mainCurrencyOnly(?Account $account): ?Account
    {
        return $account !== null && $account->isInMainCurrency() ? $account : null;
    }

    /**
     * The account a card or account number in an SMS value belongs to ({to} or {from}, the other side of a
     * transfer), read like {account}: its last run of digits.
     */
    public function forNumber(mixed $value): ?Account
    {
        $owner = self::ownerOf(['account' => $value], $this->numbers());

        return $owner === null ? null : $this->accounts()->find($owner);
    }

    /**
     * Whether the owner keeps accounts at all (an open one exists): until then an SMS about money moving
     * between accounts makes nothing, as before accounts.
     */
    public function hasOpenAccount(): bool
    {
        return $this->accounts()->contains(fn (Account $account) => ! $account->isClosed());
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

    /**
     * An account by id from the list this matcher already read (null when it isn't there): the account an SMS's
     * transaction just landed on, without reading it again.
     */
    public function account(int $id): ?Account
    {
        return $this->accounts()->find($id);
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
            $run = self::runOf($data[$key] ?? null);

            if ($run !== null && ($owner = self::match($run['digits'], $numbers, $run['masked'])) !== null) {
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
        return self::runOf($value)['digits'] ?? null;
    }

    /**
     * The last run of digits in an SMS value long enough to be a number, with whether a mask ("X", "x" or "*")
     * directly follows it: DIB sometimes only reveals the first digits and masks the rest ("456XXXX"), so that
     * run is a prefix of the stored number, not the whole thing.
     *
     * @return ?array{digits: string, masked: bool}
     */
    private static function runOf(mixed $value): ?array
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = (string) $value;

        if (! preg_match_all('/\d+/', $value, $runs, PREG_OFFSET_CAPTURE) || $runs[0] === []) {
            return null;
        }

        // A masked number can end in a shorter run ("002-100-4567***-02"): skip it and take the one before
        foreach (array_reverse($runs[0]) as [$digits, $offset]) {
            if (strlen($digits) < self::MIN_DIGITS) {
                continue;
            }

            $next = $value[$offset + strlen($digits)] ?? '';

            return ['digits' => $digits, 'masked' => in_array($next, ['X', 'x', '*'], true)];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function hasNumber(array $data): bool
    {
        return self::digitsOf($data['account'] ?? null) !== null || self::digitsOf($data['card'] ?? null) !== null;
    }

    /**
     * The account whose number the digits end with (or, when a mask directly follows the digits, whose number
     * they start with instead, since the digits are then only the number's visible prefix); the longest such
     * number wins.
     *
     * @param  array<string, int>  $numbers
     */
    private static function match(string $digits, array $numbers, bool $masked = false): ?int
    {
        $best = null;
        $bestLength = 0;

        foreach ($numbers as $number => $accountId) {
            $number = (string) $number;
            $length = strlen($number);

            $suffix = $length <= strlen($digits) && str_ends_with($digits, $number);
            $prefix = $masked && $length >= strlen($digits) && str_starts_with($number, $digits);

            if ($length > $bestLength && ($suffix || $prefix)) {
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
     * The one account the sender's messages of the last 90 days landed on: the single account their messages
     * that reached one all share. A message naming a number that isn't this candidate account (another one,
     * or none at all) means the sender isn't reliably this account (a registered card and an unregistered
     * one from the same bank, say), so none is guessed; a message naming no number doesn't count against it.
     */
    private function senderAccount(string $sender): ?int
    {
        $rows = DB::table('sms')
            ->join('transactions', 'transactions.id', '=', 'sms.transaction_id')
            ->where('sms.sender', $sender)
            ->where('sms.received_at', '>=', now()->subDays(self::SENDER_DAYS))
            ->select('sms.meta', 'transactions.account_id')
            ->get();

        $landed = $rows->pluck('account_id')->filter(fn ($id) => $id !== null)->unique();

        if ($landed->count() !== 1) {
            return null;
        }

        $candidate = (int) $landed->first();
        $numbers = $this->numbers();

        foreach ($rows as $row) {
            $meta = json_decode((string) $row->meta, true);
            $data = is_array($meta) ? ($meta['data'] ?? []) : [];

            if (self::hasNumber($data) && self::ownerOf($data, $numbers) !== $candidate) {
                return null;
            }
        }

        return $candidate;
    }
}
