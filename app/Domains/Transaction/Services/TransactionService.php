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
     * Without a direction, money in for an income brand and out for the rest (one query for the brand's
     * category; a caller that already has it passes the direction).
     */
    public function create(
        float $amount,
        int $brandId,
        DateTimeInterface|string $createdAt,
        ?string $note = null,
        ?int $accountId = null,
        ?string $direction = null,
    ): Transaction {
        return Transaction::query()->create([
            'amount' => $amount,
            'brand_id' => $brandId,
            'created_at' => $createdAt,
            'note' => $note,
            'account_id' => $accountId,
            'direction' => $direction ?? Transaction::directionFor(
                Brand::query()->join('categories', 'categories.id', '=', 'brands.category_id')->whereKey($brandId)->value('categories.type')
            ),
        ]);
    }

    /**
     * Changes only what's given: null leaves a field as it is, and an empty note clears it. The account is
     * changed only when $changeAccount is set, so null can take a transaction off its account.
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

        // Off no account to one, with no direction given, takes what its SMS template says now rather than the
        // migration's guess from the brand (changeAccount() does the same for a bulk move)
        if ($changeAccount && $accountId !== null && $direction === null && $transaction->account_id === null) {
            $direction = app(AccountService::class)->directionsFromSms([$id])[$id] ?? null;
        }

        $changes = array_filter([
            'amount' => $amount,
            'brand_id' => $brandId,
            'created_at' => $createdAt,
            'direction' => $direction,
        ], fn ($value) => $value !== null);

        if ($changeAccount) {
            $changes['account_id'] = $accountId;
        }

        if ($note !== null) {
            $changes['note'] = $note === '' ? null : $note;
        }

        $transaction->update($changes);

        return $transaction->fresh();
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

