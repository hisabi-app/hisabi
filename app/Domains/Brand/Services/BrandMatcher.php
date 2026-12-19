<?php

namespace App\Domains\Brand\Services;

use App\Domains\Brand\Models\Brand;
use Illuminate\Database\Eloquent\Collection;

/**
 * Finds the brand an SMS merchant belongs to. One instance serves a request or a queue job
 * (it's a scoped binding), so a sync of many messages reads the brand list once. Any brand
 * saved or deleted drops the list (see AppServiceProvider), so it's never matched against a
 * stale one.
 */
class BrandMatcher
{
    private ?Collection $brands = null;

    /**
     * The brand an SMS merchant belongs to: the one whose name, or one of its aliases,
     * appears in it. The longest match wins, so "LULU LAUNDRY CO" goes to Laundry rather
     * than Lulu; on a tie the oldest brand wins. An alias may use * for any text in
     * between, e.g. "LIFE * PHY" for "1485 LIFE 138 PHY".
     */
    public function match(string $merchant): ?Brand
    {
        $best = null;
        $bestLength = 0;

        foreach ($this->brands() as $brand) {
            foreach ([$brand->name, ...($brand->aliases ?? [])] as $candidate) {
                $length = static::matchLength((string) $candidate, $merchant);

                if ($length > $bestLength) {
                    $best = $brand;
                    $bestLength = $length;
                }
            }
        }

        return $best;
    }

    // The matching brand, or a new one named after the merchant (no category until the owner picks one)
    public function matchOrCreate(string $merchant): Brand
    {
        if ($brand = $this->match($merchant)) {
            return $brand;
        }

        $brands = $this->brands();
        $brand = Brand::create(['name' => $merchant]);

        // Saving it dropped the list; put it back with the new brand rather than reading every brand again
        $this->brands = $brands->push($brand);

        return $brand;
    }

    public function forget(): void
    {
        $this->brands = null;
    }

    /**
     * The existing brands whose name or alias $name would be found within, the way match() finds a brand
     * name within an SMS merchant. Used before naming a new brand: a name caught here would, once made a
     * brand, go on to catch these brands' own future SMS merchants too (and any merchant resembling them).
     *
     * @return Collection<int, Brand>
     */
    public function caughtBy(string $name): Collection
    {
        return $this->brands()->filter(function (Brand $brand) use ($name) {
            foreach ([$brand->name, ...($brand->aliases ?? [])] as $candidate) {
                if (static::matchLength($name, (string) $candidate) > 0) {
                    return true;
                }
            }

            return false;
        })->values();
    }

    private function brands(): Collection
    {
        return $this->brands ??= Brand::query()->orderBy('id')->get();
    }

    /**
     * How much of the SMS merchant a brand name or alias covers, 0 when it doesn't appear.
     */
    private static function matchLength(string $candidate, string $name): int
    {
        $parts = array_values(array_filter(array_map('trim', explode('*', $candidate)), fn ($part) => $part !== ''));

        if ($parts === []) {
            return 0;
        }

        $pattern = '/' . implode('.*', array_map(fn ($part) => preg_quote($part, '/'), $parts)) . '/iu';

        return preg_match($pattern, $name) ? array_sum(array_map('mb_strlen', $parts)) : 0;
    }
}
