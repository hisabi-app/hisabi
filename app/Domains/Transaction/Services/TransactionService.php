<?php

namespace App\Domains\Transaction\Services;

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
            ->with(['brand.category'])
            ->paginate($perPage);
    }

    // Every transaction, oldest first, read a chunk at a time
    public function getAllForExport(): LazyCollection
    {
        return Transaction::query()
            ->with(['brand.category'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->lazy(500);
    }

    public function create(float $amount, int $brandId, DateTimeInterface|string $createdAt, ?string $note = null): Transaction
    {
        return Transaction::query()->create([
            'amount' => $amount,
            'brand_id' => $brandId,
            'created_at' => $createdAt,
            'note' => $note,
        ]);
    }

    /**
     * Changes only what's given: null leaves a field as it is, and an empty note clears it.
     */
    public function update(
        int $id,
        ?float $amount = null,
        ?int $brandId = null,
        DateTimeInterface|string|null $createdAt = null,
        ?string $note = null,
    ): Transaction {
        $transaction = Transaction::query()->findOrFail($id);

        $changes = array_filter([
            'amount' => $amount,
            'brand_id' => $brandId,
            'created_at' => $createdAt,
        ], fn ($value) => $value !== null);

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

        return Transaction::query()->with('brand.category')->whereIn('id', $ids)->get();
    }

    public function delete(int $id): Transaction
    {
        $transaction = Transaction::query()->findOrFail($id);
        $transaction->delete();
        return $transaction;
    }
}

