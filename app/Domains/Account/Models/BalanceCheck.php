<?php

namespace App\Domains\Account\Models;

use App\Domains\Transaction\Models\Transaction;
use Database\Factories\BalanceCheckFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "On this day the balance was X": typed in, read from an SMS, or taken from a statement. Its balance is as the
 * bank shows it, held for assets and owed for debts. A typed check sits at the end of its day, after every
 * transaction that day; one tied to a transaction sits right after it.
 */
class BalanceCheck extends Model
{
    use HasFactory;

    public const TYPED = 'typed';
    public const SMS = 'sms';
    public const STATEMENT = 'statement';
    public const AI = 'ai';

    protected $fillable = ['account_id', 'at', 'transaction_id', 'balance', 'source', 'sms_id', 'accepted_at', 'meta'];

    protected $casts = [
        // A decimal column comes back from MySQL as a string; JSON and arithmetic want a number
        'balance' => 'float',
        'at' => 'datetime',
        'accepted_at' => 'datetime',
        'meta' => 'array',
    ];

    protected static function newFactory(): BalanceCheckFactory
    {
        return BalanceCheckFactory::new();
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
