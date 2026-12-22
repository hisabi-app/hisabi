<?php

namespace App\Domains\Transaction\Services;

use App\Domains\Account\Services\AccountService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Transaction\Models\Transaction;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\QueryBuilder;
use Spatie\QueryBuilder\AllowedFilter;

class TransactionService
{
    public function getPaginated(int $perPage = 50): LengthAwarePaginator
    {
        return QueryBuilder::for(Transaction::class)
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
                // "none" lists the transactions whose brand was deleted
                AllowedFilter::callback('brand_id', function ($query, $value) {
                    $value === 'none' ? $query->whereNull('brand_id') : $query->whereIn('brand_id', (array) $value);
                }),
                // "none" lists the transactions on no account
                AllowedFilter::callback('account_id', function ($query, $value) {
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
            ->with(['brand.category', 'account'])
            ->paginate($perPage);
    }

    // Every transaction, oldest first, read a chunk at a time (each chunk with its brands and accounts)
    public function getAllForExport(): LazyCollection
    {
        return Transaction::query()
            ->with(['brand.category', 'account'])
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

        $transaction->update($changes);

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

        if ($accountId !== null) {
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

        return Transaction::query()->with(['brand.category', 'account'])->whereIn('id', $ids)->get();
    }

    public function delete(int $id): Transaction
    {
        $transaction = Transaction::query()->findOrFail($id);
        $transaction->delete();
        return $transaction;
    }
}

