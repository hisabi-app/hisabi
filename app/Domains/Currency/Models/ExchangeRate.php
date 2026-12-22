<?php

namespace App\Domains\Currency\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What one unit of a currency was worth in the main currency on a day: fetched from Frankfurter, or typed in
 * Settings for one it doesn't cover. Read through ExchangeRates, which also knows the pegged ones.
 */
class ExchangeRate extends Model
{
    public const FETCHED = 'fetched';
    public const TYPED = 'typed';

    protected $fillable = ['day', 'currency', 'rate', 'source'];

    // `day` stays a plain 'Y-m-d' string: a date cast would write a time too, which SQLite then compares as text
    protected $casts = [
        // A decimal column comes back from MySQL as a string; JSON and arithmetic want a number
        'rate' => 'float',
    ];
}
