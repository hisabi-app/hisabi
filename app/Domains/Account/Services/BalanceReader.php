<?php

namespace App\Domains\Account\Services;

use App\BusinessLogic\SmsBalances;
use App\Domains\Account\Models\Account;
use App\Domains\Account\Models\BalanceCheck;
use App\Domains\Sms\Models\Sms;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Balance checks from what banks write in their SMS (hisabi.sms_balances, read by SmsBalances): one per SMS
 * (balance_checks.sms_id is unique), tied to the transaction the SMS made and standing right after it, on the account
 * that transaction is on. {balance} is what a current, savings or cash account holds (a card or a loan can't take it:
 * a bank's "available balance" there would be credit left, not what's owed); {available} is a card's available limit,
 * so what's owed is the card's limit less it (and a card without a limit gets no check). An SMS whose transaction is
 * on no account gives none until it's put on one, and a check follows its transaction to another account (follow()).
 * Never touches the transactions.
 */
class BalanceReader
{
    // Stored SMS read at a time
    private const CHUNK = 500;

    // The accounts a {balance} can be: what they hold, as the bank shows it
    private const HOLDING = [Account::CURRENT, Account::SAVINGS, Account::CASH];

    public function __construct(
        private readonly AccountMatcher $accounts
    ) {}

    /**
     * The check an SMS gives ($body is the message it was read from, its own body without it), when it made a
     * transaction ($transaction, read when not given) that is on an account and it has no check yet. Returns whether
     * one was added.
     */
    public function fromSms(Sms $sms, ?string $body = null, ?Transaction $transaction = null): bool
    {
        if ($sms->id === null || $sms->transaction_id === null) {
            return false;
        }

        $transaction ??= Transaction::query()->find($sms->transaction_id, ['id', 'account_id', 'created_at']);
        $account = $transaction?->account_id !== null ? $this->accounts->account((int) $transaction->account_id) : null;

        if ($account === null) {
            return false;
        }

        return $this->insert([[
            'sms_id' => (int) $sms->id,
            'body' => $body ?? (string) $sms->body,
            'transaction_id' => (int) $transaction->id,
            'account_id' => $account->id,
            'created_at' => $transaction->created_at->format('Y-m-d H:i:s'),
            'received_at' => $sms->received_at,
        ]], collect([$account->id => $account])) > 0;
    }

    /**
     * Brings the checks read from these transactions' SMS in line with the accounts they're on now (call it after
     * moving them), a chunk at a time, in a fixed number of queries per chunk:
     * - a check whose transaction is on another account now moves with it: its balance read again for that account
     *   (a card's available limit needs that card's limit), no longer marked right, or removed when the account can't
     *   take it;
     * - a check whose transaction is on no account now is removed;
     * - a transaction on an account whose SMS has no check yet gets one.
     * A check on the account its transaction is on is left as it is. Never touches the transactions. Returns how many
     * checks it moved, removed or added.
     *
     * @param  array<int, int>  $transactionIds
     */
    public function follow(array $transactionIds): int
    {
        $changed = 0;

        foreach (array_chunk(array_values(array_unique(array_map('intval', $transactionIds))), self::CHUNK) as $ids) {
            $changed += $this->move($ids);
            $changed += $this->read(fn (QueryBuilder $query) => $query->whereIn('transactions.id', $ids));
        }

        return $changed;
    }

    /**
     * Moves or removes the SMS checks of these transactions that sit on another account than theirs (none: removed).
     *
     * @param  array<int, int>  $ids
     */
    private function move(array $ids): int
    {
        $accountOf = DB::table('transactions')->whereIn('id', $ids)->pluck('account_id', 'id')->map(fn ($id) => $id === null ? null : (int) $id);
        $checks = BalanceCheck::query()
            ->where('source', BalanceCheck::SMS)
            ->whereIn('transaction_id', $ids)
            ->get()
            ->filter(fn (BalanceCheck $check) => $accountOf->has($check->transaction_id) && $accountOf[$check->transaction_id] !== (int) $check->account_id);

        if ($checks->isEmpty()) {
            return 0;
        }

        $accounts = Account::query()
            ->whereKey($checks->map(fn (BalanceCheck $check) => $accountOf[$check->transaction_id])->filter()->unique()->values()->all())
            // B5: balanceOf() needs the currency too, to keep a check off an account not in the main one
            ->get(['id', 'kind', 'credit_limit', 'currency'])
            ->keyBy('id');

        $removed = [];
        $moved = [];
        $metas = [];

        foreach ($checks as $check) {
            $account = $accounts->get($accountOf[$check->transaction_id]);
            $reading = self::readingOf($check);
            $balance = $account ? self::balanceOf($account, $reading) : null;

            if ($balance === null) {
                $removed[] = $check->id;

                continue;
            }

            $moved[$account->id][$check->id] = $balance;
            // B6: the limit used, so a later credit_limit change can tell what it was read against
            $metas[$check->id] = $reading['kind'] === SmsBalances::AVAILABLE
                ? json_encode(['available' => $reading['amount'], 'limit' => $account->credit_limit])
                : null;
        }

        if ($removed !== []) {
            DB::table('balance_checks')->whereIn('id', $removed)->delete();
        }

        foreach ($moved as $accountId => $balances) {
            // Each its own balance and meta, in one UPDATE
            DB::table('balance_checks')->whereIn('id', array_keys($balances))->update([
                'account_id' => $accountId,
                'balance' => DB::raw(self::caseRaw(array_map(fn (float $balance) => sprintf('%.3F', $balance), $balances))),
                'meta' => DB::raw(self::caseRaw(array_intersect_key($metas, $balances), quote: true)),
                // "It's right" was said of the other account's gap
                'accepted_at' => null,
                'updated_at' => now()->format('Y-m-d H:i:s'),
            ]);
        }

        return count($removed) + array_sum(array_map('count', $moved));
    }

    /**
     * Every stored SMS of a transaction on an account (on $accountId only, when given): the checks they're missing.
     * Returns how many were added.
     */
    public function readStored(?int $accountId = null): int
    {
        return $this->read(fn (QueryBuilder $query) => $accountId === null ? $query : $query->where('transactions.account_id', $accountId));
    }

    /**
     * The stored SMS $scope narrows, without a check yet, whose transaction is on an account, read a chunk at a time.
     */
    private function read(callable $scope): int
    {
        // B5: balanceOf() needs the currency too, to keep a check off an account not in the main one
        $accounts = Account::query()->get(['id', 'kind', 'credit_limit', 'currency'])->keyBy('id');
        $added = 0;

        $scope(DB::table('sms')
            ->join('transactions', 'transactions.id', '=', 'sms.transaction_id')
            ->leftJoin('balance_checks', 'balance_checks.sms_id', '=', 'sms.id')
            ->whereNull('balance_checks.id')
            ->whereNotNull('transactions.account_id'))
            ->select('sms.id', 'sms.body', 'sms.transaction_id', 'sms.received_at', 'transactions.account_id', 'transactions.created_at')
            ->chunkById(self::CHUNK, function (Collection $rows) use ($accounts, &$added) {
                $added += $this->insert($rows->map(fn ($row) => [
                    'sms_id' => (int) $row->id,
                    'body' => (string) $row->body,
                    'transaction_id' => (int) $row->transaction_id,
                    'account_id' => (int) $row->account_id,
                    'created_at' => (string) $row->created_at,
                    'received_at' => $row->received_at,
                ])->all(), $accounts);
            }, 'sms.id', 'id');

        return $added;
    }

    /**
     * Adds the checks these SMS give, skipping one whose SMS has a check already (also when another request adds it
     * at the same moment: the unique sms_id lets one in). Returns how many were added.
     *
     * @param  array<int, array{sms_id: int, body: string, transaction_id: int, account_id: int, created_at: string, received_at: mixed}>  $messages
     * @param  Collection<int, Account>  $accounts  by id
     */
    private function insert(array $messages, Collection $accounts): int
    {
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];

        foreach ($messages as $message) {
            $account = $accounts->get($message['account_id']);
            $reading = SmsBalances::read($message['body']);

            if ($account === null || $reading === null || ($balance = self::balanceOf($account, $reading)) === null) {
                continue;
            }

            $rows[] = [
                'account_id' => $account->id,
                // THE PLACEMENT RULE: a timed transaction's own moment; a midnight one, its SMS's own time on that
                // date when it's the same date, else the end of that day
                'at' => self::placeOf($message['created_at'], $message['received_at'] ?? null),
                'transaction_id' => $message['transaction_id'],
                'balance' => $balance,
                'source' => BalanceCheck::SMS,
                'sms_id' => $message['sms_id'],
                'accepted_at' => null,
                // B6: a limit reading keeps the limit it was read against, so a later credit_limit change can tell
                'meta' => $reading['kind'] === SmsBalances::AVAILABLE ? json_encode(['available' => $reading['amount'], 'limit' => $account->credit_limit]) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $rows === [] ? 0 : DB::table('balance_checks')->insertOrIgnore($rows);
    }

    /**
     * Re-reads every SMS check on the account with its current kind and limit: the balance itself for a {balance}
     * reading (unchanged, since it never depended on the account), the card's current credit_limit less
     * meta.available for a limit reading. One CASE UPDATE; a check the account can no longer take (its kind
     * changed, or a card lost its limit) is deleted. Returns how many changed (updated or removed).
     */
    public function reread(Account $account): int
    {
        $checks = BalanceCheck::query()->where('account_id', $account->id)->where('source', BalanceCheck::SMS)->get(['id', 'balance', 'meta']);

        if ($checks->isEmpty()) {
            return 0;
        }

        $removed = [];
        $balances = [];
        $metas = [];

        foreach ($checks as $check) {
            $reading = self::readingOf($check);
            $balance = self::balanceOf($account, $reading);

            if ($balance === null) {
                $removed[] = $check->id;

                continue;
            }

            $balances[$check->id] = $balance;
            $metas[$check->id] = $reading['kind'] === SmsBalances::AVAILABLE
                ? json_encode(['available' => $reading['amount'], 'limit' => $account->credit_limit])
                : null;
        }

        if ($removed !== []) {
            DB::table('balance_checks')->whereIn('id', $removed)->delete();
        }

        if ($balances !== []) {
            DB::table('balance_checks')->whereIn('id', array_keys($balances))->update([
                'balance' => DB::raw(self::caseRaw(array_map(fn (float $balance) => sprintf('%.3F', $balance), $balances))),
                'meta' => DB::raw(self::caseRaw($metas, quote: true)),
                'updated_at' => now()->format('Y-m-d H:i:s'),
            ]);
        }

        return count($removed) + count($balances);
    }

    /**
     * Recomputes `at` for these transactions' SMS checks (none without one), after their own moment changed: the
     * placement rule read again, from their created_at and their SMS's received_at. One CASE UPDATE. Returns how
     * many were placed.
     *
     * @param  array<int, int>  $transactionIds
     */
    public function place(array $transactionIds): int
    {
        $ids = array_values(array_unique(array_map('intval', $transactionIds)));

        if ($ids === []) {
            return 0;
        }

        $rows = DB::table('balance_checks as c')
            ->join('transactions as ct', 'ct.id', '=', 'c.transaction_id')
            ->leftJoin('sms', 'sms.id', '=', 'c.sms_id')
            ->where('c.source', BalanceCheck::SMS)
            ->whereIn('c.transaction_id', $ids)
            ->select('c.id', 'ct.created_at as transaction_at', 'sms.received_at')
            ->get();

        if ($rows->isEmpty()) {
            return 0;
        }

        $values = [];
        foreach ($rows as $row) {
            $values[(int) $row->id] = self::placeOf((string) $row->transaction_at, $row->received_at);
        }

        DB::table('balance_checks')->whereIn('id', array_keys($values))->update([
            'at' => DB::raw(self::caseRaw($values, quote: true)),
            'updated_at' => now()->format('Y-m-d H:i:s'),
        ]);

        return count($values);
    }

    /**
     * THE PLACEMENT RULE for an SMS check: a timed transaction's own created_at; a midnight one (00:00:00, an SMS
     * without a time of its own), its SMS's own time on that date when received_at falls on the same date, else
     * that date at 23:59:59 (after everything else that day).
     */
    private static function placeOf(string $transactionCreatedAt, mixed $receivedAt): string
    {
        if (substr($transactionCreatedAt, 11, 8) !== '00:00:00') {
            return $transactionCreatedAt;
        }

        $date = substr($transactionCreatedAt, 0, 10);
        $receivedAt = $receivedAt instanceof \DateTimeInterface ? $receivedAt->format('Y-m-d H:i:s') : (string) ($receivedAt ?? '');

        return substr($receivedAt, 0, 10) === $date ? $date . ' ' . substr($receivedAt, 11, 8) : $date . ' 23:59:59';
    }

    /**
     * A `CASE id WHEN ... END` raw expression setting one column from $values (check id => value): numbers written
     * as literals unquoted, or, quoted, a string (single quotes doubled, as both MySQL and SQLite escape them) or
     * SQL NULL.
     *
     * @param  array<int, mixed>  $values
     */
    private static function caseRaw(array $values, bool $quote = false): string
    {
        return 'CASE id ' . implode(' ', array_map(
            fn (int $id, mixed $value) => 'WHEN ' . $id . ' THEN ' . ($value === null ? 'NULL' : ($quote ? "'" . str_replace("'", "''", (string) $value) . "'" : $value)),
            array_keys($values),
            $values,
        )) . ' END';
    }

    /**
     * The balance a reading gives the account, as the screen shows it: a balance as it is for a current, savings or
     * cash account, or for a card with a limit, the limit less what's available. Null when the account can't take it.
     *
     * @param  array{kind: string, amount: float}  $reading
     */
    private static function balanceOf(Account $account, array $reading): ?float
    {
        // B5: a bank writes this balance in the main currency, so it can't be what an account in another currency
        // holds (it would read 3.67x, or whatever the rate is, over) — insert() then skips it, move() removes it
        if (! $account->isInMainCurrency()) {
            return null;
        }

        if ($reading['kind'] === SmsBalances::BALANCE) {
            return in_array($account->kind, self::HOLDING, true) ? round($reading['amount'], 3) + 0.0 : null;
        }

        if ($account->kind !== Account::CREDIT_CARD || $account->credit_limit === null) {
            return null;
        }

        return round($account->credit_limit - $reading['amount'], 3) + 0.0;
    }

    /**
     * What a check read from its SMS: a card's available limit (kept in its meta), or the balance itself.
     *
     * @return array{kind: string, amount: float}
     */
    private static function readingOf(BalanceCheck $check): array
    {
        $available = $check->meta['available'] ?? null;

        return is_numeric($available)
            ? ['kind' => SmsBalances::AVAILABLE, 'amount' => (float) $available]
            : ['kind' => SmsBalances::BALANCE, 'amount' => $check->balance];
    }
}
