<?php

namespace App\Domains\Transaction\Services;

use App\Domains\Account\Services\AccountService;
use App\Domains\Account\Services\BalanceReader;
use App\Domains\Brand\Models\Brand;
use App\Domains\Currency\Services\ExchangeRates;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Models\Transfer;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\QueryBuilder;
use Spatie\QueryBuilder\AllowedFilter;

class TransactionService
{
    /**
     * A page of transactions, newest first. A transfer is one row (its out-leg; Transaction::scopeOneRowPerTransfer())
     * unless the list is filtered to an account, which shows each of its legs.
     */
    public function getPaginated(int $perPage = 50): LengthAwarePaginator
    {
        $byAccount = false;

        $transactions = QueryBuilder::for(Transaction::class)
            ->allowedFilters([
                AllowedFilter::callback('search', function ($query, $value) {
                    $query->where(function($q) use ($value) {
                        $q->where('amount', 'LIKE', "%$value%")
                            ->orWhere('note', 'LIKE', "%$value%")
                            ->orWhereHas('brand', function($builder) use($value) {
                                $builder->where('name', 'LIKE', "%$value%");
                            });
                    });
                }),
                // "none" lists the transactions whose brand was deleted (transfer legs have none, and aren't listed)
                AllowedFilter::callback('brand_id', function ($query, $value) {
                    $value === 'none'
                        ? $query->whereNull('brand_id')->where('kind', Transaction::STANDARD)
                        : $query->whereIn('brand_id', (array) $value);
                }),
                // "none" lists the transactions on no account
                AllowedFilter::callback('account_id', function ($query, $value) use (&$byAccount) {
                    $byAccount = true;
                    $value === 'none' ? $query->whereNull('account_id') : $query->whereIn('account_id', (array) $value);
                }),
                AllowedFilter::callback('category_id', function ($query, $value) {
                    $query->whereHas('brand', function($builder) use($value) {
                        $builder->where('category_id', $value);
                    });
                }),
                AllowedFilter::callback('date_from', function ($query, $value) {
                    $query->whereDate('created_at', '>=', $value);
                }),
                AllowedFilter::callback('date_to', function ($query, $value) {
                    $query->whereDate('created_at', '<=', $value);
                }),
            ])
            ->allowedIncludes(['brand.category'])
            ->allowedSorts(['id', 'amount', 'created_at'])
            ->defaultSort('-id')
            ->with(['brand.category', 'account']);

        // The filters ran above; an account's own list shows every leg on it
        if (! $byAccount) {
            $transactions->oneRowPerTransfer();
        }

        $page = $transactions->paginate($perPage);
        Transaction::loadTransfers($page->getCollection());

        return $page;
    }

    // Every transaction, oldest first, read a chunk at a time (each chunk with its brands and accounts)
    public function getAllForExport(): LazyCollection
    {
        return Transaction::query()
            ->with(['brand.category', 'account', ...Transaction::TRANSFER_RELATIONS])
            ->orderBy('created_at')
            ->orderBy('id')
            ->lazy(500);
    }

    /**
     * Without a direction, money in for an income brand and out for the rest. Shaped against the brand's
     * category type (B5): money the "wrong" way for it (a refund, or its mirror) is stored negative instead,
     * so the category's total nets it rather than double counting it.
     */
    public function create(
        float $amount,
        int $brandId,
        DateTimeInterface|string $createdAt,
        ?string $note = null,
        ?int $accountId = null,
        ?string $direction = null,
    ): Transaction {
        $categoryType = $this->categoryTypeOf($brandId);
        [$amount, $direction] = Transaction::shape($amount, $direction ?? Transaction::directionFor($categoryType), $categoryType);

        return Transaction::query()->create([
            'amount' => $amount,
            'brand_id' => $brandId,
            'created_at' => $createdAt,
            'note' => $note,
            'account_id' => $accountId,
            'direction' => $direction,
        ]);
    }

    /**
     * Changes only what's given: null leaves a field as it is, and an empty note clears it. The account is
     * changed only when $changeAccount is set, so null can take a transaction off its account.
     *
     * An amount, brand or direction given is shaped (B5) against the resulting brand's category type, unless
     * it resolves to the same amount, brand and real direction (movesIn()) already stored, in which case
     * neither is touched at all — so re-saving Edit's own values, or a note/date/account-only edit, never
     * nudges a total, even an older refund still stored the raw way (+X/in on a spending brand).
     */
    public function update(
        int $id,
        ?float $amount = null,
        ?int $brandId = null,
        DateTimeInterface|string|null $createdAt = null,
        ?string $note = null,
        ?int $accountId = null,
        ?string $direction = null,
        bool $changeAccount = false,
    ): Transaction {
        $transaction = Transaction::query()->findOrFail($id);

        // A leg has no brand to give it, and its other side moves with it: it's changed as a transfer
        if ($transaction->isLeg()) {
            throw ValidationException::withMessages(['id' => 'This is one side of a transfer. Change it as a transfer.']);
        }

        // The Edit form always sends a date-only value; keeping it on the same day it's already on keeps the
        // time too (an SMS's), which setting the date alone would move to midnight, silently dropping it off a
        // same-day balance check
        if (is_string($createdAt) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $createdAt) && $createdAt === $transaction->created_at->format('Y-m-d')) {
            $createdAt = null;
        }

        // 'amount' is deliberately left out here: it's only ever set below, through shape() (or raw, alongside an
        // SMS-read direction) — never as the plain given value, which the unchanged check below could otherwise
        // still end up writing back over a stored refund's negative sign
        $changes = array_filter([
            'brand_id' => $brandId,
            'created_at' => $createdAt,
        ], fn ($value) => $value !== null);

        $smsDirection = null;
        if ($changeAccount && $accountId !== null && $direction === null && $transaction->account_id === null) {
            // Off no account to one, with no direction given, takes what its SMS template says now rather than
            // the migration's guess from the brand (changeAccount() does the same for a bulk move): the bank's
            // own fact, written raw and never shaped like a refund would be
            $smsDirection = app(AccountService::class)->directionsFromSms([$id])[$id] ?? null;
        }

        if ($smsDirection !== null) {
            $changes['direction'] = $smsDirection;

            // B7: Edit always sends the shown (positive) amount, so only its size can really differ; writing it
            // raw turned a stored refund's negative amount into a plain purchase. Keep the stored sign and skip
            // the write entirely when the size hasn't changed, so a refund re-saved this way stays a refund.
            if ($amount !== null && abs(abs($amount) - abs($transaction->amount)) >= 0.0005) {
                $changes['amount'] = $transaction->amount < 0 ? -abs($amount) : abs($amount);
            }
        } elseif ($amount !== null || $brandId !== null || $direction !== null) {
            $brandForType = $brandId ?? $transaction->brand_id;
            $categoryType = $this->categoryTypeOf($brandForType);
            $abs = abs($amount ?? $transaction->amount);
            $dir = $direction ?? ($transaction->movesIn() ? Transaction::IN : Transaction::OUT);

            $unchanged = (int) $brandForType === (int) $transaction->brand_id
                && abs($abs - abs($transaction->amount)) < 0.0005
                && $dir === ($transaction->movesIn() ? Transaction::IN : Transaction::OUT);

            if (! $unchanged) {
                [$changes['amount'], $changes['direction']] = Transaction::shape($abs, $dir, $categoryType);
            }
        }

        if ($changeAccount) {
            $changes['account_id'] = $accountId;
        }

        if ($note !== null) {
            $changes['note'] = $note === '' ? null : $note;
        }

        $moved = $changeAccount && ($transaction->account_id === null ? null : (int) $transaction->account_id) !== ($accountId === null ? null : (int) $accountId);

        $transaction->update($changes);

        // The balance its SMS carries goes where it went: moved with it, read for it, or gone with no account
        if ($moved) {
            app(BalanceReader::class)->follow([$id]);
        }

        // B7: a date/time edit can move a midnight check's place (its own moment, or the end of its new day)
        if (array_key_exists('created_at', $changes)) {
            app(BalanceReader::class)->place([$id]);
        }

        return $transaction->fresh();
    }

    // The category type of a brand (null without one), for shape(): one query, shared by create() and update()
    private function categoryTypeOf(?int $brandId): ?string
    {
        return $brandId
            ? Brand::query()->join('categories', 'categories.id', '=', 'brands.category_id')->whereKey($brandId)->value('categories.type')
            : null;
    }

    // Moves every one of them to the brand, or none if one is gone. Counted before the UPDATE:
    // MySQL's affected rows leave out a row that already had this brand.
    public function changeBrand(array $ids, int $brandId): Collection
    {
        $ids = array_values(array_unique($ids));

        if (Transaction::query()->whereIn('id', $ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['ids' => 'Some of these transactions no longer exist. Reload and try again.']);
        }

        // A transfer has no brand: unlinking it (or "it wasn't a transfer") gives its legs one
        if (Transaction::query()->whereIn('id', $ids)->where('kind', Transaction::TRANSFER)->exists()) {
            throw ValidationException::withMessages(['ids' => 'Transfers have no brand. Leave them out, or unlink them first.']);
        }

        Transaction::query()->whereIn('id', $ids)->update(['brand_id' => $brandId]);

        return Transaction::query()->with(['brand.category', 'account'])->whereIn('id', $ids)->get();
    }

    // Puts every one of them on the account (none with null), or none if one is gone, like changeBrand.
    public function changeAccount(array $ids, ?int $accountId): Collection
    {
        $ids = array_values(array_unique($ids));

        if (Transaction::query()->whereIn('id', $ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['ids' => 'Some of these transactions no longer exist. Reload and try again.']);
        }

        // The ones that really move, whose SMS balances go with them
        $moving = Transaction::query()
            ->whereIn('id', $ids)
            ->where(fn ($query) => $accountId === null
                ? $query->whereNotNull('account_id')
                : $query->whereNull('account_id')->orWhere('account_id', '!=', $accountId))
            ->pluck('id')
            ->all();

        if ($accountId !== null) {
            $this->refuseOneAccountTransfers($ids, $accountId);

            // Rows moving off no account take the direction their SMS template says now, like assignPast(): the
            // migration's backfill could only guess it from the brand, so a past credit shouldn't count as money
            // out. One already on another account keeps its direction untouched.
            $unassigned = Transaction::query()->whereIn('id', $ids)->whereNull('account_id')->pluck('direction', 'id')->all();

            if ($unassigned !== []) {
                $directions = app(AccountService::class)->directionsFromSms(array_keys($unassigned)) + $unassigned;

                // preserveKeys: groupBy re-indexes a group from 0 otherwise, losing the transaction ids its keys are
                foreach (collect($directions)->groupBy(fn (string $direction) => $direction, true) as $direction => $group) {
                    Transaction::query()->whereIn('id', $group->keys()->all())->update(['account_id' => $accountId, 'direction' => $direction]);
                }
            }
        }

        Transaction::query()->whereIn('id', $ids)->update(['account_id' => $accountId]);

        // Their amounts are in the new account's currency now: base_amount follows, whatever that currency is —
        // B4: a hasForeignAccounts() guard here skipped refreshing rows moved onto the last main-currency account
        // (e.g. just after deleting the only foreign one), leaving their old, converted base_amount stale
        if ($moving !== []) {
            app(ExchangeRates::class)->refresh($moving);
        }

        app(BalanceReader::class)->follow($moving);

        $moved = Transaction::query()->with(['brand.category', 'account'])->whereIn('id', $ids)->get();
        Transaction::loadTransfers($moved);

        return $moved;
    }

    /**
     * A transfer's two legs stay on two accounts: moving legs onto $accountId mustn't leave both sides of one there.
     *
     * @param  array<int, int>  $ids
     */
    private function refuseOneAccountTransfers(array $ids, int $accountId): void
    {
        $moving = array_flip($ids);

        $transfers = Transfer::query()
            ->whereNotNull('out_transaction_id')
            ->whereNotNull('in_transaction_id')
            ->where(fn ($query) => $query->whereIn('out_transaction_id', $ids)->orWhereIn('in_transaction_id', $ids))
            ->with(['outTransaction:id,account_id', 'inTransaction:id,account_id'])
            ->get();

        foreach ($transfers as $transfer) {
            $sides = array_map(
                fn (Transaction $leg) => isset($moving[$leg->id]) ? $accountId : $leg->account_id,
                [$transfer->outTransaction, $transfer->inTransaction],
            );

            if ($sides[0] === $sides[1]) {
                throw ValidationException::withMessages(['account_id' => 'That would put both sides of a transfer on one account.']);
            }
        }
    }

    /**
     * Deletes one transaction. A transfer leg's other side stays, one-sided (the foreign key empties its side), and a
     * transfer left with neither side goes.
     */
    public function delete(int $id): Transaction
    {
        $transaction = Transaction::query()->findOrFail($id);

        $transferIds = Transfer::query()
            ->where('out_transaction_id', $id)
            ->orWhere('in_transaction_id', $id)
            ->pluck('id')
            ->all();

        $transaction->delete();

        if ($transferIds !== []) {
            // What the foreign keys do, said here too, so it holds wherever they aren't enforced
            Transfer::query()->whereKey($transferIds)->where('out_transaction_id', $id)->update(['out_transaction_id' => null]);
            Transfer::query()->whereKey($transferIds)->where('in_transaction_id', $id)->update(['in_transaction_id' => null]);
            Transfer::query()->whereKey($transferIds)->whereNull('out_transaction_id')->whereNull('in_transaction_id')->delete();
        }

        return $transaction;
    }
}

