<?php

namespace App\Domains\Transfer\Services;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Services\AccountMatcher;
use App\Domains\Account\Services\BalanceReader;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use App\Domains\Currency\Services\ExchangeRates;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\Transfer;
use App\Domains\Transfer\Models\TransferDismissal;
use App\Models\SmsTemplate;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Transfers: money moving between two of the owner's accounts, as two legs (kind transfer, no brand, a positive
 * amount each, out on one account and in on the other) and the transfer that links them. Legs never go through
 * Transaction::shape(): they have no category to be a refund against. Each leg's amount is in its own account's
 * currency: between two currencies the in leg takes what arrived (received_amount), required then; in one currency
 * it's the amount. The callers (CQRS handlers, the SMS pipeline) hold the database transaction.
 */
class TransferService
{
    // Where the other side of a brand's transactions moved into an account is (moveBrand()): left waiting for "Where
    // did it come from?", or an account the owner doesn't track; else another account
    public const WAITING = 'waiting';
    public const UNTRACKED = 'untracked';

    // The category types whose brands' transactions can move into an account: money put aside
    public const MOVABLE_TYPES = [Category::SAVINGS, Category::INVESTMENT];

    // How many of a brand's transactions moveBrand() reads and writes at a time
    public const MOVE_CHUNK = 500;

    // Legs are stored positive; an amount this close is the same amount (as TransferMatcher compares them)
    private const SAME_AMOUNT = 0.0005;

    public function __construct(
        private readonly TransferMatcher $matcher,
        private readonly AccountMatcher $accounts,
        private readonly BalanceReader $balances,
        private readonly ExchangeRates $rates,
    ) {}

    /**
     * Money moved by hand: a leg leaving $fromAccountId, one arriving on $toAccountId ($receivedAmount there, in its
     * currency: required when the two accounts' currencies differ, the same amount otherwise), at $at, both with the
     * note, and the transfer linking them.
     */
    public function create(int $fromAccountId, int $toAccountId, float $amount, ?float $receivedAmount, string $at, ?string $note = null): Transfer
    {
        if ($fromAccountId === $toAccountId) {
            throw ValidationException::withMessages(['to_account_id' => 'A transfer moves money between two different accounts.']);
        }

        $this->checkReceived($fromAccountId, $toAccountId, $amount, $receivedAmount);

        $out = $this->makeLeg($fromAccountId, Transaction::OUT, $amount, $at, $note);
        $in = $this->makeLeg($toAccountId, Transaction::IN, $receivedAmount ?? $amount, $at, $note);

        return $this->withLegs(Transfer::query()->create(['out_transaction_id' => $out->id, 'in_transaction_id' => $in->id]));
    }

    /**
     * One leg on $accountId, money $direction (out or in), waiting for its other side: settle() then says where it
     * went (another account, which links or makes that side, or an account the owner doesn't track). A statement
     * line naming a transfer is added this way.
     */
    public function addLeg(int $accountId, string $direction, float $amount, string $at, ?string $note = null): Transaction
    {
        if (! in_array($direction, [Transaction::OUT, Transaction::IN], true)) {
            throw ValidationException::withMessages(['direction' => 'The direction is out or in.']);
        }

        return $this->makeLeg($accountId, $direction, $amount, $at, $note);
    }

    /**
     * Changes a transfer as one thing. Each leg moves to its side's account ($fromAccountId for the out,
     * $toAccountId for the in) and takes the amount ($receivedAmount for the in, $amount without it), the day
     * ($time when given, else the time it had when the day stays the same) and, when $changeNote, the note. Null
     * is allowed only for a side the transfer doesn't track (it stays one-sided); given an account instead, that
     * side's leg is made there.
     */
    public function update(
        int $id,
        ?int $fromAccountId,
        ?int $toAccountId,
        float $amount,
        ?float $receivedAmount,
        string $date,
        ?string $time = null,
        ?string $note = null,
        bool $changeNote = false,
    ): Transfer {
        $transfer = Transfer::query()->lockForUpdate()->findOrFail($id);
        $transfer->load(['outTransaction', 'inTransaction']);

        if ($fromAccountId === null && $transfer->outTransaction !== null) {
            throw ValidationException::withMessages(['from_account_id' => 'Pick the account it came from.']);
        }

        if ($toAccountId === null && $transfer->inTransaction !== null) {
            throw ValidationException::withMessages(['to_account_id' => 'Pick the account it went to.']);
        }

        if ($fromAccountId !== null && $fromAccountId === $toAccountId) {
            throw ValidationException::withMessages(['to_account_id' => 'A transfer moves money between two different accounts.']);
        }

        if ($fromAccountId !== null && $toAccountId !== null) {
            $this->checkReceived($fromAccountId, $toAccountId, $amount, $receivedAmount);
        }

        $note = $note === '' ? null : $note;
        $sides = [
            Transaction::OUT => [$transfer->outTransaction, $fromAccountId, $amount],
            Transaction::IN => [$transfer->inTransaction, $toAccountId, $receivedAmount ?? $amount],
        ];

        $moved = [];
        $repositioned = [];

        foreach ($sides as $direction => [$leg, $accountId, $legAmount]) {
            if ($leg !== null) {
                if (($leg->account_id === null ? null : (int) $leg->account_id) !== $accountId) {
                    $moved[] = $leg->id;
                }

                $moment = $this->moment($date, $time, $leg);
                if ($moment !== $leg->created_at->format('Y-m-d H:i:s')) {
                    $repositioned[] = $leg->id;
                }

                $leg->update([
                    'account_id' => $accountId,
                    'amount' => abs($legAmount),
                    'created_at' => $moment,
                    ...($changeNote ? ['note' => $note] : []),
                ]);

                continue;
            }

            if ($accountId === null) {
                continue;
            }

            // The side it didn't track is now one of the owner's accounts: its leg is made there
            $other = $direction === Transaction::OUT ? $transfer->inTransaction : $transfer->outTransaction;
            $leg = $this->makeLeg($accountId, $direction, $legAmount, $this->moment($date, $time, $other), $changeNote ? $note : $other?->note);
            $transfer->update([$direction === Transaction::OUT ? 'out_transaction_id' : 'in_transaction_id' => $leg->id]);
        }

        // A leg read from an SMS takes the balance it carries to its new account
        $this->balances->follow($moved);

        // B7: a leg's moment can move a midnight check's place (its own moment, or the end of its new day)
        if ($repositioned !== []) {
            $this->balances->place($repositioned);
        }

        return $this->withLegs($transfer->fresh());
    }

    /**
     * Removes the transfer and both its legs. Returns the ids of the legs deleted.
     *
     * @return array<int, int>
     */
    public function delete(int $id): array
    {
        $transfer = Transfer::query()->lockForUpdate()->findOrFail($id);
        $ids = array_values(array_filter([$transfer->out_transaction_id, $transfer->in_transaction_id]));

        $transfer->delete();
        Transaction::query()->whereKey($ids)->get()->each->delete();

        return $ids;
    }

    /**
     * Two transactions on different accounts, one money out and one money in, become the legs of one transfer.
     * A standard one keeps its brand on the transfer (Unlink gives it back) and is stored as a leg: no brand, a
     * positive amount, and the way its money really moved (a refund stored negative moved the other way).
     */
    public function link(int $outId, int $inId): Transfer
    {
        if ($outId === $inId) {
            throw ValidationException::withMessages(['in_transaction_id' => 'Pick two different transactions: one money out, one money in.']);
        }

        $out = Transaction::query()->lockForUpdate()->findOrFail($outId);
        $in = Transaction::query()->lockForUpdate()->findOrFail($inId);

        foreach (['out_transaction_id' => $out, 'in_transaction_id' => $in] as $key => $transaction) {
            if ($transaction->account_id === null) {
                throw ValidationException::withMessages([$key => 'Put both transactions on their accounts first: a transfer moves money between two accounts.']);
            }

            if ($this->matcher->isOnTransfer($transaction)) {
                throw ValidationException::withMessages([$key => 'This one is already part of a transfer. Unlink it first.']);
            }
        }

        if ($out->account_id === $in->account_id) {
            throw ValidationException::withMessages(['in_transaction_id' => 'Both are on the same account; a transfer moves money between two accounts.']);
        }

        if ($out->movesIn()) {
            throw ValidationException::withMessages(['out_transaction_id' => 'This one brought money in. Choose the money that left an account.']);
        }

        if (! $in->movesIn()) {
            throw ValidationException::withMessages(['in_transaction_id' => 'This one took money out. Choose the money that arrived on an account.']);
        }

        $brands = ['out_brand_id' => $out->isLeg() ? null : $out->brand_id, 'in_brand_id' => $in->isLeg() ? null : $in->brand_id];

        foreach ([Transaction::OUT => $out, Transaction::IN => $in] as $direction => $transaction) {
            $transaction->update([
                'kind' => Transaction::TRANSFER,
                'brand_id' => null,
                'amount' => abs($transaction->amount),
                'direction' => $direction,
            ]);
        }

        return $this->withLegs(Transfer::query()->create(['out_transaction_id' => $out->id, 'in_transaction_id' => $in->id, ...$brands]));
    }

    /**
     * Both legs become standard transactions again, with the brands they had before they were linked (shaped
     * against the brand's category like any brand given: Transaction::shape()), or none, so they show in
     * "without a brand". The transfer goes, and the pair isn't suggested again. Returns the transactions.
     *
     * @return Collection<int, Transaction>
     */
    public function unlink(int $id): Collection
    {
        $transfer = Transfer::query()->lockForUpdate()->findOrFail($id);
        $transfer->load(['outTransaction', 'inTransaction']);

        $brands = Brand::query()
            ->with('category')
            ->whereKey(array_filter([$transfer->out_brand_id, $transfer->in_brand_id]))
            ->get()
            ->keyBy('id');

        $movedFrom = $transfer->moved_from;

        $legs = collect([
            [$transfer->outTransaction, $brands->get($transfer->out_brand_id)],
            [$transfer->inTransaction, $brands->get($transfer->in_brand_id)],
        ])->filter(fn (array $side) => $side[0] !== null);

        $transfer->delete();

        if ($transfer->outTransaction && $transfer->inTransaction) {
            $this->dismiss($transfer->outTransaction->id, $transfer->inTransaction->id);
        }

        return $legs->map(function (array $side) use ($movedFrom) {
            [$leg, $brand] = $side;

            // The leg moveBrand() made from the brand's own row goes back exactly as it was (B1); any other leg
            // (made fresh, or linked to a candidate) is shaped against its old brand's category like any brand given
            if ($movedFrom !== null && (int) $leg->id === (int) $movedFrom['transaction_id'] && (int) $leg->account_id === (int) $movedFrom['on']) {
                $this->restoreMoved($leg, $brand, $movedFrom);
            } else {
                $this->standard($leg, $brand);
            }

            return $leg->fresh();
        })->values();
    }

    /**
     * A row moveBrand() turned into a leg goes back to exactly what it was: its old brand (null if it's gone), its
     * old account (null if it's gone), its old direction, and its old amount — except in the old account's currency
     * (or the main one, with none), where the leg's own amount (any edit made to it while it was a leg is kept)
     * takes the old amount's sign instead, so the row round-trips. Never shaped (Transaction::shape()): unlike a
     * brand simply given back, this one already carries its own history. When the account changes back, a balance
     * check its SMS carries follows it, as update() does.
     *
     * @param  array{transaction_id: int, account_id: ?int, on: int, amount: float, direction: string}  $movedFrom
     */
    private function restoreMoved(Transaction $leg, ?Brand $brand, array $movedFrom): void
    {
        $oldAccountId = $movedFrom['account_id'] !== null && Account::query()->whereKey($movedFrom['account_id'])->exists()
            ? (int) $movedFrom['account_id']
            : null;

        $sameCurrency = $this->rates->currencyOf((int) $movedFrom['on']) === $this->rates->currencyOf($oldAccountId);
        $amount = $sameCurrency
            ? abs((float) $leg->amount) * ($movedFrom['amount'] < 0 ? -1 : 1)
            : (float) $movedFrom['amount'];

        $leg->update([
            'kind' => Transaction::STANDARD,
            'brand_id' => $brand?->id,
            'account_id' => $oldAccountId,
            'direction' => $movedFrom['direction'],
            'amount' => $amount,
        ]);

        if ($oldAccountId !== (int) $movedFrom['on']) {
            $this->balances->follow([$leg->id]);
        }
    }

    /**
     * Remembers that these two aren't a transfer, so they're never suggested again.
     */
    public function dismiss(int $outId, int $inId): void
    {
        TransferDismissal::query()->firstOrCreate(['out_transaction_id' => $outId, 'in_transaction_id' => $inId]);
    }

    /**
     * Answers "Where did it go?" for a leg still waiting for its other side, with one of:
     * - $accountId: links the waiting leg there that fits it best (the other direction, the same amount, within
     *   4 days either way) or makes that leg;
     * - $untracked: a one-sided transfer, to or from an account the owner doesn't track;
     * - $brandId: it wasn't a transfer: a standard transaction at that brand, its direction kept, shaped against
     *   the brand's category like any brand given (a refund is stored negative).
     * Returns the transactions it leaves: both legs (out first), the one leg, or the standard transaction.
     *
     * @return Collection<int, Transaction>
     */
    public function settle(int $legId, ?int $accountId = null, bool $untracked = false, ?int $brandId = null): Collection
    {
        $leg = Transaction::query()->lockForUpdate()->findOrFail($legId);

        if (! $leg->isLeg() || $this->matcher->isOnTransfer($leg)) {
            throw ValidationException::withMessages(['id' => $leg->isLeg()
                ? 'This is already part of a transfer.'
                : 'This isn\'t a transfer waiting for its other side.']);
        }

        if ($brandId !== null) {
            $this->standard($leg, Brand::query()->with('category')->findOrFail($brandId));

            return collect([$leg->fresh()]);
        }

        if ($untracked) {
            Transfer::query()->create([$leg->direction === Transaction::OUT ? 'out_transaction_id' : 'in_transaction_id' => $leg->id]);

            return collect([$leg->fresh()]);
        }

        if ($accountId === null) {
            throw ValidationException::withMessages(['account_id' => 'Choose the other account, an account you don\'t track, or a brand.']);
        }

        if ($accountId === $leg->account_id) {
            throw ValidationException::withMessages(['account_id' => 'That\'s the account it\'s on. Choose the other side\'s account.']);
        }

        // Waiting legs pair in one currency only; across two, the other side is made at the day's rate (edited as a
        // transfer when the bank's figure differs)
        $other = $this->matcher->closestWaiting($leg, $accountId, false)
            ?? $this->makeLeg($accountId, $leg->direction === Transaction::OUT ? Transaction::IN : Transaction::OUT, $this->otherSideAmount($leg, $accountId, 'account_id'), $leg->created_at, $leg->note);

        // Refused only when the leg waiting there was linked by something else in the meantime
        $transfer = $this->matcher->tryLink($leg, $other)
            ?? throw ValidationException::withMessages(['account_id' => 'That changed in the meantime. Reload and try again.']);

        return collect([$transfer->outTransaction()->first(), $transfer->inTransaction()->first()]);
    }

    /**
     * The leg a transfer SMS describes (its template has a transfer option), on the account its number or sender
     * points at. When {to} or {from} names another of the owner's accounts, that side is linked too: the leg
     * waiting there (its SMS came first) or one made for it. Otherwise it's linked to the one waiting leg that
     * fits (TransferMatcher::autoLink), or left waiting. Nothing until the owner keeps an open account, as
     * before accounts.
     */
    public function legFromSms($sms, SmsTemplate $template): ?Transaction
    {
        $data = $sms->meta['data'] ?? [];
        $amount = Transaction::amountFromSms($data);

        if ($amount === null || ! $this->accounts->hasOpenAccount()) {
            return null;
        }

        $account = $this->accounts->forSms($data, $sms->sender);
        $direction = $template->transfer();
        $leg = $this->makeLeg($account?->id, $direction, $amount, Transaction::momentFromSms($data), null);

        $number = $data[$direction === Transaction::OUT ? 'to' : 'from'] ?? $data['to'] ?? $data['from'] ?? null;
        $other = $number !== null ? $this->accounts->forNumber($number) : null;

        if ($other !== null && $other->id !== $account?->id) {
            // In another currency, the other side is made at the day's rate; with none for it, the leg waits
            $otherAmount = $this->rates->currencyOf($account?->id) === strtoupper((string) $other->currency)
                ? $amount
                : $this->rates->convert($amount, $this->rates->currencyOf($account?->id), (string) $other->currency, $leg->created_at);

            if ($otherAmount === null) {
                return $leg;
            }

            $counterpart = $this->matcher->closestWaiting($leg, $other->id, true)
                ?? $this->makeLeg($other->id, $direction === Transaction::OUT ? Transaction::IN : Transaction::OUT, $otherAmount, $leg->created_at, null);

            $this->matcher->tryLink($leg, $counterpart);

            return $leg;
        }

        $this->matcher->autoLink($leg);

        return $leg;
    }

    /**
     * What moveBrand() would do, changing nothing (one query, plus goalsOverCategory()'s own): how many transactions
     * move, how many go into the account and how many out of it, each with its total in the main currency, the first
     * and last day, how many are on another account already (their other side is that account, whatever $other
     * says), and the goals over the brand's category that would switch to tracking the account instead (B2).
     *
     * @return array{count: int, into: array{count: int, total: float}, out_of: array{count: int, total: float}, earliest: ?string, latest: ?string, already_on_accounts: int, goals: array<int, array{id: int, name: string, becomes: string}>}
     */
    public function previewMove(int $brandId, int $accountId, string|int|null $other): array
    {
        [$brand, $account] = $this->moveParts($brandId, $accountId, $other);

        $into = $this->movesIntoSql($account->id);
        $elsewhere = "transactions.account_id IS NOT NULL AND transactions.account_id <> {$account->id}";
        $main = 'ABS(COALESCE(transactions.base_amount, 0))';

        $row = DB::table('transactions')
            ->where('transactions.brand_id', $brand->id)
            ->selectRaw('COUNT(*) as count')
            ->selectRaw("SUM(CASE WHEN {$into} THEN 1 ELSE 0 END) as into_count")
            ->selectRaw("SUM(CASE WHEN {$into} THEN {$main} ELSE 0 END) as into_total")
            ->selectRaw("SUM(CASE WHEN {$into} THEN 0 ELSE {$main} END) as out_total")
            ->selectRaw("SUM(CASE WHEN {$elsewhere} THEN 1 ELSE 0 END) as elsewhere")
            ->selectRaw('MIN(transactions.created_at) as earliest, MAX(transactions.created_at) as latest')
            ->first();

        $count = (int) $row->count;
        $intoCount = (int) $row->into_count;

        return [
            'count' => $count,
            'into' => ['count' => $intoCount, 'total' => round((float) $row->into_total, 3) + 0.0],
            'out_of' => ['count' => $count - $intoCount, 'total' => round((float) $row->out_total, 3) + 0.0],
            'earliest' => $row->earliest ? substr((string) $row->earliest, 0, 10) : null,
            'latest' => $row->latest ? substr((string) $row->latest, 0, 10) : null,
            'already_on_accounts' => (int) $row->elsewhere,
            'goals' => $this->goalsOverCategory((int) $brand->category_id, $brand->id)->values()->all(),
        ];
    }

    /**
     * A savings or investment brand's history becomes transfers on $accountId: money put aside is money moved into an
     * account, not a category's total. Every one of the brand's transactions becomes a leg there, its brand kept on
     * its transfer (Unlink gives it back), in its amount converted to the account's currency at its day's rate:
     *
     * - On no account, or on $accountId itself: the transaction becomes the leg on $accountId, money in for a positive
     *   amount (put aside) and out for a negative one (taken back), or, for one there read from a bank SMS, the way the
     *   bank says the money moved. Its other side is $other: WAITING leaves it waiting for "Where did it come from?"
     *   (no transfer yet, so no brand kept); UNTRACKED makes it one-sided; another account's id links it to the one
     *   leg waiting there, or the one transaction without a category, that fits it (the other direction, the same
     *   amount in one currency, within 4 days, never a pair dismissed before), or makes that side there.
     * - On another account X: the money moved between X and $accountId, so it stays on X as X's leg, the way it really
     *   moved there (X's balance doesn't change, and an SMS's balance check stays right), and the other side is made on
     *   $accountId, whatever $other says.
     *
     * Totals: spending and income don't change (a savings or investment brand is neither, and a candidate with a
     * category is never taken), and $accountId's balance moves by the net. A fixed number of queries per MOVE_CHUNK
     * transactions, and one INSERT for each side made; the caller holds the database transaction. Returns how many
     * moved and what changed: each transaction written (its changed columns before and after), the transactions
     * and transfers made, and, once every transaction has moved, any goal over the brand's category left holding
     * nothing of its own switched to tracking $accountId instead (B2), so a caller can record it all for undo.
     *
     * @return array{moved: int, made: int, linked: int, changed: array<int, array{old: array<string, mixed>, new: array<string, mixed>}>, created_transactions: array<int, int>, created_transfers: array<int, int>, goal_category_removed: array<int, array<string, mixed>>, goal_account_created: array<int, array<string, mixed>>}
     */
    public function moveBrand(int $brandId, int $accountId, string|int|null $other): array
    {
        [$brand, $account, $otherSide] = $this->moveParts($brandId, $accountId, $other);

        $rate = $this->rates->lookup(DB::table('accounts')->pluck('currency')->push(ExchangeRates::main()));
        $stamp = now()->format('Y-m-d H:i:s');
        $result = ['moved' => 0, 'made' => 0, 'linked' => 0, 'changed' => [], 'created_transactions' => [], 'created_transfers' => []];
        $used = [];

        Transaction::query()
            ->where('brand_id', $brand->id)
            ->lockForUpdate()
            ->chunkById(self::MOVE_CHUNK, function (EloquentCollection $rows) use ($brand, $account, $otherSide, $rate, $stamp, &$used, &$result) {
                $this->moveChunk($rows, $brand, $account, $otherSide, $rate, $stamp, $used, $result);
            });

        return [...$result, ...$this->switchGoalsToAccount((int) $brand->category_id, $brand->id, $account->id)];
    }

    /**
     * Back to a standard transaction: at $brand (shaped against its category), or without a brand when there's none.
     */
    private function standard(Transaction $leg, ?Brand $brand): void
    {
        if ($brand === null) {
            $leg->update(['kind' => Transaction::STANDARD, 'brand_id' => null]);

            return;
        }

        [$amount, $direction] = Transaction::shape(abs($leg->amount), $leg->direction, $brand->category?->type);

        $leg->update([
            'kind' => Transaction::STANDARD,
            'brand_id' => $brand->id,
            'amount' => $amount,
            'direction' => $direction,
        ]);
    }

    /**
     * Between two currencies, a transfer says what arrived: required then, and in one currency what arrived is what
     * left (422 on received_amount otherwise).
     */
    private function checkReceived(int $fromAccountId, int $toAccountId, float $amount, ?float $receivedAmount): void
    {
        $accounts = Account::query()->whereKey([$fromAccountId, $toAccountId])->get(['id', 'name', 'currency'])->keyBy('id');
        $from = $accounts->get($fromAccountId);
        $to = $accounts->get($toAccountId);

        if ($from === null || $to === null) {
            return;
        }

        $fromCurrency = strtoupper((string) $from->currency);
        $toCurrency = strtoupper((string) $to->currency);

        if ($fromCurrency !== $toCurrency && $receivedAmount === null) {
            throw ValidationException::withMessages(['received_amount' => "{$from->name} is in {$fromCurrency} and {$to->name} in {$toCurrency}: say how much arrived, in {$toCurrency}."]);
        }

        if ($fromCurrency === $toCurrency && $receivedAmount !== null && abs($receivedAmount - $amount) >= 0.0005) {
            throw ValidationException::withMessages(['received_amount' => "{$from->name} and {$to->name} are both in {$fromCurrency}, so what arrived is what left."]);
        }
    }

    /**
     * What a waiting leg's other side comes to on $accountId: the same amount in one currency, else at the leg's day's
     * rate (422 under $key when either currency has no rate).
     */
    private function otherSideAmount(Transaction $leg, int $accountId, string $key): float
    {
        $from = $this->rates->currencyOf($leg->account_id === null ? null : (int) $leg->account_id);
        $to = $this->rates->currencyOf($accountId);

        if ($from === $to) {
            return (float) $leg->amount;
        }

        return $this->rates->convert((float) $leg->amount, $from, $to, $leg->created_at)
            ?? throw ValidationException::withMessages([$key => "There's no rate between {$from} and {$to} yet. Type one in Settings, or add the transfer by hand with what arrived."]);
    }

    private function makeLeg(?int $accountId, string $direction, float $amount, mixed $at, ?string $note): Transaction
    {
        return Transaction::query()->create([
            'amount' => abs($amount),
            'brand_id' => null,
            'created_at' => $at,
            'note' => $note,
            'account_id' => $accountId,
            'direction' => $direction,
            'kind' => Transaction::TRANSFER,
        ]);
    }

    /**
     * A leg's moment for $date: at $time when given; else the time $leg already has when it's on that day (an
     * SMS's, kept through an edit); else the start of the day.
     */
    private function moment(string $date, ?string $time, ?Transaction $leg): string
    {
        if ($time !== null && $time !== '') {
            return $date . ' ' . (strlen($time) === 5 ? $time . ':00' : $time);
        }

        if ($leg !== null && $leg->created_at?->format('Y-m-d') === $date) {
            return $leg->created_at->format('Y-m-d H:i:s');
        }

        return $date . ' 00:00:00';
    }

    private function withLegs(Transfer $transfer): Transfer
    {
        return $transfer->load(['outTransaction', 'inTransaction']);
    }

    /**
     * The brand (a savings or investment one), the account its transactions move into (an open one) and their other
     * side: WAITING, UNTRACKED or another open account ("account:12", or its id). 422 otherwise.
     *
     * @return array{0: Brand, 1: Account, 2: string|Account}
     */
    private function moveParts(int $brandId, int $accountId, string|int|null $other): array
    {
        $brand = Brand::query()->with('category')->findOrFail($brandId);

        if (! in_array($brand->category?->type, self::MOVABLE_TYPES, true)) {
            throw ValidationException::withMessages(['brand' => "Only a savings or investment brand's transactions move into an account; "
                . $brand->name . ($brand->category ? " is in {$brand->category->name}." : ' has no category.')]);
        }

        $account = Account::query()->find($accountId)
            ?? throw ValidationException::withMessages(['account_id' => 'Pick the account they move into.']);

        if ($account->isClosed()) {
            throw ValidationException::withMessages(['account_id' => "{$account->name} is closed; pick an open account."]);
        }

        $other = is_string($other) ? trim($other) : $other;

        if ($other === null || $other === '' || $other === self::WAITING) {
            return [$brand, $account, self::WAITING];
        }

        if ($other === self::UNTRACKED) {
            return [$brand, $account, self::UNTRACKED];
        }

        $id = is_int($other) ? $other : (preg_match('/^(?:account:)?(\d+)$/', $other, $match) ? (int) $match[1] : null);
        $from = $id === null ? null : Account::query()->find($id);

        if ($from === null) {
            throw ValidationException::withMessages(['other' => 'Say where the money came from: another account, an account you don\'t track, or later.']);
        }

        if ($from->id === $account->id) {
            throw ValidationException::withMessages(['other' => "That's the account they move into. Pick the account the money came from."]);
        }

        if ($from->isClosed()) {
            throw ValidationException::withMessages(['other' => "{$from->name} is closed; pick an open account."]);
        }

        return [$brand, $account, $from];
    }

    /**
     * Once every one of the brand's transactions is a leg, a goal over its category that's left holding nothing of
     * its own switches to tracking $accountId instead (B2): the category no longer says anything the account
     * doesn't already. Its goal_category rows go (read whole first, so undo brings them back) and a goal_account
     * row is added for $accountId, unless it already tracks it (read back whole too). Reuses goalsOverCategory()
     * (at most two queries), a handful more for the goals that actually switch — rare enough this isn't chunked.
     *
     * @return array{goal_category_removed: array<int, array<string, mixed>>, goal_account_created: array<int, array<string, mixed>>}
     */
    private function switchGoalsToAccount(int $categoryId, int $brandId, int $accountId): array
    {
        $removed = [];
        $created = [];

        foreach ($this->goalsOverCategory($categoryId, $brandId) as $goal) {
            if ($goal['becomes'] !== 'account') {
                continue;
            }

            $rows = DB::table('goal_category')->where('goal_id', $goal['id'])->get()->map(fn ($row) => (array) $row)->all();

            if ($rows === []) {
                continue;
            }

            DB::table('goal_category')->where('goal_id', $goal['id'])->delete();
            array_push($removed, ...$rows);

            if (! DB::table('goal_account')->where('goal_id', $goal['id'])->where('account_id', $accountId)->exists()) {
                $stamp = now()->format('Y-m-d H:i:s');
                $newId = DB::table('goal_account')->insertGetId(['goal_id' => $goal['id'], 'account_id' => $accountId, 'created_at' => $stamp, 'updated_at' => $stamp]);
                $created[] = (array) DB::table('goal_account')->find($newId);
            }
        }

        return ['goal_category_removed' => $removed, 'goal_account_created' => $created];
    }

    /**
     * Goals over $categoryId (the brand's own), each with whether moving $brandId's transactions out of it leaves it
     * holding nothing of its own: "account" when none of the goal's categories (it can span more than one) has a
     * transaction at another brand, "less" when one still does. At most two queries: the goals and their full
     * category sets in one (a subquery), then which of those categories still hold a transaction at another brand
     * in a second — skipped when no goal is over this category at all.
     *
     * @return Collection<int, array{id: int, name: string, becomes: string}>
     */
    private function goalsOverCategory(int $categoryId, int $brandId): Collection
    {
        $rows = DB::table('goal_category as gc')
            ->join('goals', 'goals.id', '=', 'gc.goal_id')
            ->whereIn('gc.goal_id', fn ($query) => $query->select('goal_id')->from('goal_category')->where('category_id', $categoryId))
            ->select('gc.goal_id', 'gc.category_id', 'goals.name')
            ->get();

        if ($rows->isEmpty()) {
            return collect();
        }

        $categoryIds = $rows->pluck('category_id')->unique()->values()->all();
        $withOther = DB::table('transactions')
            ->join('brands', 'brands.id', '=', 'transactions.brand_id')
            ->whereIn('brands.category_id', $categoryIds)
            ->where('transactions.brand_id', '<>', $brandId)
            ->distinct()
            ->pluck('brands.category_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $rows->groupBy('goal_id')->map(fn (Collection $goalRows) => [
            'id' => (int) $goalRows->first()->goal_id,
            'name' => $goalRows->first()->name,
            'becomes' => array_intersect($goalRows->pluck('category_id')->map(fn ($id) => (int) $id)->all(), $withOther) === [] ? 'account' : 'less',
        ])->values();
    }

    /**
     * Whether a transaction's leg on account $accountId would bring money in, in SQL (moveDirection(), for a preview):
     * on another account, the other way from how it moved there; on the account and read from an SMS, the way it moved;
     * else by its sign.
     */
    private function movesIntoSql(int $accountId): string
    {
        $movesIn = "((transactions.direction = 'in' AND transactions.amount >= 0) OR (transactions.direction = 'out' AND transactions.amount < 0))";
        $fromSms = 'EXISTS (SELECT 1 FROM sms WHERE sms.transaction_id = transactions.id)';

        return "(CASE WHEN transactions.account_id IS NOT NULL AND transactions.account_id <> {$accountId} THEN (CASE WHEN {$movesIn} THEN 0 ELSE 1 END)"
            . " WHEN transactions.account_id = {$accountId} AND {$fromSms} THEN (CASE WHEN {$movesIn} THEN 1 ELSE 0 END)"
            . ' WHEN transactions.amount >= 0 THEN 1 ELSE 0 END) = 1';
    }

    /**
     * The way a brand's transaction moves money on $account once it's a leg there: in for a positive amount (put aside),
     * out for a negative one (taken back); for one on that account read from a bank SMS, the way the bank says it moved;
     * for one on another account, the other way from how it moved there.
     */
    private function moveDirection(Transaction $transaction, Account $account, bool $fromSms): string
    {
        $on = $transaction->account_id === null ? null : (int) $transaction->account_id;

        return match (true) {
            $on !== null && $on !== $account->id => $transaction->movesIn() ? Transaction::OUT : Transaction::IN,
            $on === $account->id && $fromSms => $transaction->movesIn() ? Transaction::IN : Transaction::OUT,
            default => $transaction->amount >= 0 ? Transaction::IN : Transaction::OUT,
        };
    }

    /**
     * One chunk of moveBrand(): reads what it needs once (the SMS behind the transactions, the dismissals, and the
     * candidates on the other account), then writes the transactions in one UPDATE, each side it makes, the
     * candidates it takes, and the transfers in one INSERT.
     *
     * @param  EloquentCollection<int, Transaction>  $rows
     * @param  Closure(string, string): ?float  $rate
     * @param  array<int, true>  $used  candidates already taken, by id
     */
    private function moveChunk(EloquentCollection $rows, Brand $brand, Account $account, string|Account $other, Closure $rate, string $stamp, array &$used, array &$result): void
    {
        $ids = $rows->modelKeys();
        $fromSms = DB::table('sms')->whereIn('transaction_id', $ids)->pluck('transaction_id')->mapWithKeys(fn ($id) => [(int) $id => true]);
        $currency = $this->rates->currencyOf($account->id);
        $plans = [];

        foreach ($rows as $row) {
            $on = $row->account_id === null ? null : (int) $row->account_id;
            $onOther = $on !== null && $on !== $account->id;
            $origin = $this->rates->currencyOf($on);
            $day = $row->created_at->format('Y-m-d');
            $amount = abs((float) $row->amount);
            $direction = $this->moveDirection($row, $account, $fromSms->has($row->id));
            $here = self::convertWith($rate, $amount, $origin, $currency, $day)
                ?? throw ValidationException::withMessages(['account_id' => "There's no rate between {$origin} and {$currency} for {$day} yet. Type one in Settings, then move them."]);

            $plans[$row->id] = [
                'row' => $row,
                'on_other' => $onOther,
                'direction' => $direction,
                'amount' => $here,
                'origin' => $origin,
                // What the transaction itself becomes: the leg on the account, or on another account its leg there
                'leg' => $onOther
                    ? ['account_id' => $on, 'amount' => round($amount, 3) + 0.0, 'direction' => self::other($direction), 'currency' => $origin]
                    : ['account_id' => $account->id, 'amount' => $here, 'direction' => $direction, 'currency' => $currency],
                'candidate' => null,
            ];
        }

        if ($other instanceof Account) {
            $this->pickCandidates($plans, $other, $used);
        }

        // The transactions themselves, in one UPDATE
        $legs = [];
        foreach ($plans as $id => $plan) {
            $leg = $plan['leg'];
            $legs[$id] = [...$leg, 'base' => self::mainWith($rate, $leg['amount'], $leg['currency'], $plan['row']->created_at->format('Y-m-d'))];
            $result['changed'][$id] = self::changeOf($plan['row'], $leg, $stamp);
        }

        $this->writeLegs($legs, $stamp);

        // The candidates taken on the other account: a transaction without a category becomes its leg too
        $standard = collect($plans)->pluck('candidate')->filter(fn (?Transaction $candidate) => $candidate !== null && ! $candidate->isLeg());
        if ($standard->isNotEmpty()) {
            $otherCurrency = $this->rates->currencyOf($other->id);
            $candidateLegs = [];

            foreach ($standard as $candidate) {
                $leg = [
                    'account_id' => (int) $candidate->account_id,
                    'amount' => round(abs((float) $candidate->amount), 3) + 0.0,
                    'direction' => $candidate->movesIn() ? Transaction::IN : Transaction::OUT,
                    'currency' => $otherCurrency,
                ];
                $candidateLegs[$candidate->id] = [...$leg, 'base' => self::mainWith($rate, $leg['amount'], $otherCurrency, $candidate->created_at->format('Y-m-d'))];
                $result['changed'][$candidate->id] = self::changeOf($candidate, $leg, $stamp);
            }

            $this->writeLegs($candidateLegs, $stamp);
        }

        // Each transfer: its two sides (or one), with the brands they had
        $transfers = [];
        $onTransfers = [];
        foreach ($plans as $id => $plan) {
            $row = $plan['row'];
            $leg = $plan['leg'];
            $sides = [$leg['direction'] => [$id, $brand->id]];

            if ($plan['on_other']) {
                // Made on the account they move into, in its currency
                $made = $this->insertLeg($account->id, $plan['direction'], $plan['amount'], $row, $currency, $rate, $stamp);
                $sides[$plan['direction']] = [$made, null];
                $result['created_transactions'][] = $made;
                $result['made']++;
            } elseif ($other === self::WAITING) {
                continue;
            } elseif ($other instanceof Account) {
                $candidate = $plan['candidate'];

                if ($candidate !== null) {
                    $sides[$plan['direction'] === Transaction::OUT ? Transaction::IN : Transaction::OUT] = [$candidate->id, $candidate->isLeg() ? null : $candidate->brand_id];
                    $result['linked']++;
                } else {
                    $otherCurrency = $this->rates->currencyOf($other->id);
                    $day = $row->created_at->format('Y-m-d');
                    $amount = self::convertWith($rate, abs((float) $row->amount), $plan['origin'], $otherCurrency, $day)
                        ?? throw ValidationException::withMessages(['other' => "There's no rate between {$plan['origin']} and {$otherCurrency} for {$day} yet. Type one in Settings, then move them."]);
                    $made = $this->insertLeg($other->id, self::other($plan['direction']), $amount, $row, $otherCurrency, $rate, $stamp);
                    $sides[self::other($plan['direction'])] = [$made, null];
                    $result['created_transactions'][] = $made;
                    $result['made']++;
                }
            }

            $transfers[] = [
                'out_transaction_id' => $sides[Transaction::OUT][0] ?? null,
                'in_transaction_id' => $sides[Transaction::IN][0] ?? null,
                'out_brand_id' => $sides[Transaction::OUT][1] ?? null,
                'in_brand_id' => $sides[Transaction::IN][1] ?? null,
                // The row's own history, so unlink() can give it back exactly as it was (B1)
                'moved_from' => json_encode([
                    'transaction_id' => $id,
                    'account_id' => $row->getRawOriginal('account_id') === null ? null : (int) $row->getRawOriginal('account_id'),
                    'on' => (int) $leg['account_id'],
                    'amount' => (float) $row->getRawOriginal('amount'),
                    'direction' => $row->getRawOriginal('direction'),
                ]),
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ];
            array_push($onTransfers, ...array_filter([$sides[Transaction::OUT][0] ?? null, $sides[Transaction::IN][0] ?? null]));
        }

        if ($transfers !== []) {
            try {
                DB::table('transfers')->insert($transfers);
            } catch (UniqueConstraintViolationException) {
                // A leg waiting on the other account was linked by something else in the meantime
                throw ValidationException::withMessages(['other' => 'That changed in the meantime. Reload and try again.']);
            }

            array_push($result['created_transfers'], ...DB::table('transfers')
                ->where(fn ($query) => $query->whereIn('out_transaction_id', $onTransfers)->orWhereIn('in_transaction_id', $onTransfers))
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all());
        }

        $result['moved'] += count($plans);
    }

    /**
     * For each transaction moving with its other side on $other (not on another account already, and in $other's
     * currency), the one leg waiting there, or the one transaction there without a category, that fits it: the other
     * direction, the same amount, within 4 days either way, not taken yet, and never dismissed as a pair with it. None,
     * or several, and that side is made instead. Two queries per chunk.
     *
     * @param  array<int, array<string, mixed>>  $plans
     * @param  array<int, true>  $used
     */
    private function pickCandidates(array &$plans, Account $other, array &$used): void
    {
        $otherCurrency = $this->rates->currencyOf($other->id);
        $wanted = array_filter($plans, fn (array $plan) => ! $plan['on_other'] && $plan['origin'] === $otherCurrency);

        if ($wanted === []) {
            return;
        }

        $days = array_map(fn (array $plan) => $plan['row']->created_at->copy()->startOfDay(), $wanted);
        $from = min($days)->copy()->subDays(TransferMatcher::DAYS);
        $to = max($days)->copy()->addDays(TransferMatcher::DAYS)->endOfDay();

        $candidates = Transaction::query()
            ->where('transactions.account_id', $other->id)
            ->whereBetween('transactions.created_at', [$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')])
            ->where(fn (Builder $query) => $this->matcher->waiting($query)
                ->orWhere(fn (Builder $standard) => $standard
                    ->where('transactions.kind', Transaction::STANDARD)
                    ->where(fn (Builder $uncategorized) => $uncategorized
                        ->whereNull('transactions.brand_id')
                        ->orWhereHas('brand', fn (Builder $brand) => $brand->whereNull('category_id')))))
            ->orderBy('transactions.created_at')
            ->orderBy('transactions.id')
            ->lockForUpdate()
            ->get();

        if ($candidates->isEmpty()) {
            return;
        }

        $dismissed = DB::table('transfer_dismissals')
            ->where(fn ($query) => $query->whereIn('out_transaction_id', array_keys($wanted))->orWhereIn('in_transaction_id', array_keys($wanted)))
            ->get(['out_transaction_id', 'in_transaction_id'])
            ->mapWithKeys(fn ($pair) => [$pair->out_transaction_id . '|' . $pair->in_transaction_id => true]);

        foreach ($wanted as $id => $plan) {
            $side = self::other($plan['direction']);
            $amount = abs((float) $plan['row']->amount);
            $day = self::dayNumber($plan['row']->created_at->format('Y-m-d'));

            $fits = $candidates->filter(function (Transaction $candidate) use ($used, $side, $amount, $day, $dismissed, $id) {
                $movesIn = $candidate->isLeg() ? $candidate->direction === Transaction::IN : $candidate->movesIn();
                [$out, $in] = $side === Transaction::OUT ? [$candidate->id, $id] : [$id, $candidate->id];

                return ! isset($used[$candidate->id])
                    && $movesIn === ($side === Transaction::IN)
                    && abs(abs((float) $candidate->amount) - $amount) < self::SAME_AMOUNT
                    && abs(self::dayNumber($candidate->created_at->format('Y-m-d')) - $day) <= TransferMatcher::DAYS
                    && ! isset($dismissed["{$out}|{$in}"]);
            });

            if ($fits->count() === 1) {
                $plans[$id]['candidate'] = $fits->first();
                $used[$fits->first()->id] = true;
            }
        }
    }

    /**
     * Writes legs in one UPDATE: each its own account, amount, direction and amount in the main currency (numbers and
     * fixed words only, written as literals), all of them kind transfer with no brand.
     *
     * @param  array<int, array{account_id: int, amount: float, direction: string, base: ?float}>  $legs
     */
    private function writeLegs(array $legs, string $stamp): void
    {
        if ($legs === []) {
            return;
        }

        $case = fn (Closure $literal) => DB::raw('CASE id ' . implode(' ', array_map(
            fn (int $id, array $leg) => 'WHEN ' . $id . ' THEN ' . $literal($leg),
            array_keys($legs),
            $legs,
        )) . ' END');

        DB::table('transactions')->whereIn('id', array_keys($legs))->update([
            'kind' => Transaction::TRANSFER,
            'brand_id' => null,
            'account_id' => $case(fn (array $leg) => (string) (int) $leg['account_id']),
            'amount' => $case(fn (array $leg) => sprintf('%.3F', $leg['amount'])),
            'direction' => $case(fn (array $leg) => $leg['direction'] === Transaction::IN ? "'in'" : "'out'"),
            'base_amount' => $case(fn (array $leg) => $leg['base'] === null ? 'NULL' : sprintf('%.3F', $leg['base'])),
            'updated_at' => $stamp,
        ]);
    }

    /**
     * A leg made for a brand's transaction moving into an account: at its moment, with its note, waiting to be linked
     * (the caller writes the transfer). Returns its id.
     */
    private function insertLeg(int $accountId, string $direction, float $amount, Transaction $for, string $currency, Closure $rate, string $stamp): int
    {
        return (int) DB::table('transactions')->insertGetId([
            'amount' => $amount,
            'brand_id' => null,
            'note' => $for->note,
            'created_at' => $for->created_at->format('Y-m-d H:i:s'),
            'updated_at' => $stamp,
            'account_id' => $accountId,
            'direction' => $direction,
            'kind' => Transaction::TRANSFER,
            'base_amount' => self::mainWith($rate, $amount, $currency, $for->created_at->format('Y-m-d')),
        ]);
    }

    /**
     * The columns a transaction becoming $leg changes, before and after (as the database held them, and as written),
     * for a caller recording it.
     *
     * @param  array{account_id: int, amount: float, direction: string}  $leg
     * @return array{old: array<string, mixed>, new: array<string, mixed>}
     */
    private static function changeOf(Transaction $transaction, array $leg, string $stamp): array
    {
        $new = [
            'kind' => Transaction::TRANSFER,
            'brand_id' => null,
            'account_id' => $leg['account_id'],
            'amount' => $leg['amount'],
            'direction' => $leg['direction'],
            'updated_at' => $stamp,
        ];
        $old = array_intersect_key($transaction->getRawOriginal(), $new);
        $changed = array_keys(array_filter($new, fn ($value, $column) => ! self::sameValue($old[$column] ?? null, $value), ARRAY_FILTER_USE_BOTH));

        return [
            'old' => array_intersect_key($old, array_flip($changed)) + array_fill_keys($changed, null),
            'new' => array_intersect_key($new, array_flip($changed)),
        ];
    }

    // 45.5 and "45.500" are the same amount; null only equals null
    private static function sameValue(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return is_numeric($a) && is_numeric($b) ? abs((float) $a - (float) $b) < 0.000001 : (string) $a === (string) $b;
    }

    // $amount in $from as it comes to in $to on $day, from a rates lookup; null when either has no rate
    private static function convertWith(Closure $rate, float $amount, string $from, string $to, string $day): ?float
    {
        if ($from === $to) {
            return round($amount, 3) + 0.0;
        }

        $fromRate = $rate($from, $day);
        $toRate = $rate($to, $day);

        return $fromRate === null || ! $toRate ? null : round($amount * $fromRate / $toRate, 3) + 0.0;
    }

    // $amount in $currency on $day, in the main currency; null with no rate
    private static function mainWith(Closure $rate, float $amount, string $currency, string $day): ?float
    {
        $dayRate = $rate($currency, $day);

        return $dayRate === null ? null : round($amount * $dayRate, 3) + 0.0;
    }

    private static function other(string $direction): string
    {
        return $direction === Transaction::OUT ? Transaction::IN : Transaction::OUT;
    }

    // A day as a whole number, so days apart is a subtraction
    private static function dayNumber(string $day): int
    {
        return intdiv((int) strtotime($day . ' 00:00:00 UTC'), 86400);
    }
}
