<?php

namespace App\Domains\Transfer\Models;

use App\Domains\Transaction\Models\Transaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money moving between two of the owner's accounts. Each side is a transaction on its own account (a leg: kind
 * transfer, no brand, its direction saying which way); a leg with no transfer yet is waiting for its other side.
 * A transfer with one side empty is one-sided: to or from an account the owner doesn't track.
 *
 * out_brand_id and in_brand_id keep the brands two ordinary transactions had before they were linked, so
 * unlinking gives them back.
 *
 * moved_from (TransferService::moveBrand(), set on the leg made from one of the brand's own rows) carries what
 * that row was before the move: {transaction_id, account_id, on, amount, direction}, so unlink() can give it back
 * exactly as it was instead of reshaping it against its old brand's category.
 */
class Transfer extends Model
{
    protected $fillable = ['out_transaction_id', 'in_transaction_id', 'out_brand_id', 'in_brand_id', 'moved_from'];

    protected $casts = ['moved_from' => 'array'];

    public function outTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'out_transaction_id');
    }

    public function inTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'in_transaction_id');
    }

    // One side on purpose: the other account isn't tracked
    public function isOneSided(): bool
    {
        return $this->out_transaction_id === null || $this->in_transaction_id === null;
    }

    /**
     * The legs it has, out first.
     *
     * @return array<int, Transaction>
     */
    public function legs(): array
    {
        return array_values(array_filter([$this->outTransaction, $this->inTransaction]));
    }
}
