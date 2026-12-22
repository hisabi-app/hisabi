<?php

namespace App\Domains\Transfer\Services;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Services\AccountMatcher;
use App\Domains\Account\Services\BalanceReader;
use App\Domains\Brand\Models\Brand;
use App\Domains\Currency\Services\ExchangeRates;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\Transfer;
use App\Domains\Transfer\Models\TransferDismissal;
use App\Models\SmsTemplate;
use Illuminate\Support\Collection;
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

        $legs = collect([
            [$transfer->outTransaction, $brands->get($transfer->out_brand_id)],
            [$transfer->inTransaction, $brands->get($transfer->in_brand_id)],
        ])->filter(fn (array $side) => $side[0] !== null);

        $transfer->delete();

        if ($transfer->outTransaction && $transfer->inTransaction) {
            $this->dismiss($transfer->outTransaction->id, $transfer->inTransaction->id);
        }

        return $legs->map(function (array $side) {
            [$leg, $brand] = $side;

            $this->standard($leg, $brand);

            return $leg->fresh();
        })->values();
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
}
