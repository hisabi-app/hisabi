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
            ->get(['id', 'kind', 'credit_limit'])
            ->keyBy('id');

        $removed = [];
        $moved = [];

        foreach ($checks as $check) {
            $account = $accounts->get($accountOf[$check->transaction_id]);
            $balance = $account ? self::balanceOf($account, self::readingOf($check)) : null;

            if ($balance === null) {
                $removed[] = $check->id;
            } else {
                $moved[$account->id][$check->id] = $balance;
            }
        }

        if ($removed !== []) {
            DB::table('balance_checks')->whereIn('id', $removed)->delete();
        }

        foreach ($moved as $accountId => $balances) {
            // Each its own balance, in one UPDATE: numbers only, written as literals
            $case = 'CASE id ' . implode(' ', array_map(
                fn (int $id, float $balance) => 'WHEN ' . $id . ' THEN ' . sprintf('%.3F', $balance),
                array_keys($balances),
                $balances,
            )) . ' END';

            DB::table('balance_checks')->whereIn('id', array_keys($balances))->update([
                'account_id' => $accountId,
                'balance' => DB::raw($case),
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
        $accounts = Account::query()->get(['id', 'kind', 'credit_limit'])->keyBy('id');
        $added = 0;

        $scope(DB::table('sms')
            ->join('transactions', 'transactions.id', '=', 'sms.transaction_id')
            ->leftJoin('balance_checks', 'balance_checks.sms_id', '=', 'sms.id')
            ->whereNull('balance_checks.id')
            ->whereNotNull('transactions.account_id'))
            ->select('sms.id', 'sms.body', 'sms.transaction_id', 'transactions.account_id', 'transactions.created_at')
            ->chunkById(self::CHUNK, function (Collection $rows) use ($accounts, &$added) {
                $added += $this->insert($rows->map(fn ($row) => [
                    'sms_id' => (int) $row->id,
                    'body' => (string) $row->body,
                    'transaction_id' => (int) $row->transaction_id,
                    'account_id' => (int) $row->account_id,
                    'created_at' => (string) $row->created_at,
                ])->all(), $accounts);
            }, 'sms.id', 'id');

        return $added;
    }

    /**
     * Adds the checks these SMS give, skipping one whose SMS has a check already (also when another request adds it
     * at the same moment: the unique sms_id lets one in). Returns how many were added.
     *
     * @param  array<int, array{sms_id: int, body: string, transaction_id: int, account_id: int, created_at: string}>  $messages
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
                // Where it stands: right after its transaction
                'at' => $message['created_at'],
                'transaction_id' => $message['transaction_id'],
                'balance' => $balance,
                'source' => BalanceCheck::SMS,
                'sms_id' => $message['sms_id'],
                'accepted_at' => null,
                'meta' => $reading['kind'] === SmsBalances::AVAILABLE ? json_encode(['available' => $reading['amount']]) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $rows === [] ? 0 : DB::table('balance_checks')->insertOrIgnore($rows);
    }

    /**
     * The balance a reading gives the account, as the screen shows it: a balance as it is for a current, savings or
     * cash account, or for a card with a limit, the limit less what's available. Null when the account can't take it.
     *
     * @param  array{kind: string, amount: float}  $reading
     */
    private static function balanceOf(Account $account, array $reading): ?float
    {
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
