<?php

namespace App\Domains\Transfer\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A pair the owner said isn't a transfer (or unlinked), never suggested again. Goes with either transaction.
 */
class TransferDismissal extends Model
{
    protected $fillable = ['out_transaction_id', 'in_transaction_id'];
}
