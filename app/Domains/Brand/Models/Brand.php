<?php

namespace App\Domains\Brand\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Domains\Category\Models\Category;
use Database\Factories\BrandFactory;
use Illuminate\Database\Eloquent\Factories\Factory;

class Brand extends Model
{
    use HasFactory;

    // The brand dialog can't save more aliases than this, or one longer than this, so merge() must never produce either
    public const MAX_ALIASES = 50;
    public const MAX_ALIAS_LENGTH = 100;

    // The per-category catch-all brand: its name is too generic to ever become an alias or be merged away
    public const OTHERS = 'Others';

    protected $fillable = ['name', 'category_id', 'aliases'];

    protected $casts = [
        'aliases' => 'array',
    ];

    protected static function newFactory(): Factory
    {
        return BrandFactory::new();
    }

    protected static function booted()
    {
        static::deleted(function ($brand) {
            $brand->transactions()->delete();
        });
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    public function transactionsCount()
    {
        return $this->transactions()->count();
    }

    public function isOthers(): bool
    {
        return mb_strtolower(trim($this->name)) === mb_strtolower(self::OTHERS);
    }

    public static function search($query): Builder
    {
        return (new static())->newQuery()
            ->where('name', 'LIKE', "%$query%")
            ->orWhereHas('category', function($builder) use($query) {
                return $builder->where('name', 'LIKE', "%$query%");
            });
    }
}
