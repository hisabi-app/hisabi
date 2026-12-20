<?php

namespace App\Domains\Brand\Services;

use App\Domains\Brand\Models\Brand;
use Illuminate\Database\Eloquent\Collection;
use WeakMap;

/**
 * Finds the brand an SMS merchant belongs to. One instance serves a request or a queue job
 * (it's a scoped binding), so a sync of many messages reads the brand list once. Any brand
 * saved or deleted drops the list (see AppServiceProvider), so it's never matched against a
 * stale one.
 */
class BrandMatcher
{
    // Patterns kept at most, so a long-running worker's memory stays bounded
    private const MAX_PATTERNS = 10000;

    private ?Collection $brands = null;

    /**
     * Each brand's name and aliases, read once per brand rather than on every match: reading a model's
     * attributes (its aliases' JSON above all) costs far more than the match itself. Dropped with the list.
     *
     * @var ?WeakMap<Brand, array<int, string>>
     */
    private ?WeakMap $names = null;

    /**
     * Each name or alias worked out as a pattern once per process (matching a statement asks for the same
     * ones hundreds of times): name or alias => [pattern, length].
     *
     * @var array<string, array{0: ?string, 1: int}>
     */
    private static array $patterns = [];

    /**
     * The brand an SMS merchant belongs to: the one whose name, or one of its aliases,
     * appears in it. The longest match wins, so "LULU LAUNDRY CO" goes to Laundry rather
     * than Lulu; on a tie the oldest brand wins. An alias may use * for any text in
     * between, e.g. "LIFE * PHY" for "1485 LIFE 138 PHY".
     *
     * $among, oldest first, stands in for the saved brands: a preview matches against brands it
     * would make as well as those there are (see all()).
     *
     * @param  ?iterable<int, Brand>  $among
     */
    public function match(string $merchant, ?iterable $among = null): ?Brand
    {
        $best = null;
        $bestLength = 0;

        foreach ($among ?? $this->brands() as $brand) {
            foreach ($this->namesOf($brand) as $candidate) {
                $length = static::matchLength($candidate, $merchant);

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
        $this->names = null;
    }

    /**
     * Every saved brand, oldest first: the list match() reads, read once per request.
     *
     * @return Collection<int, Brand>
     */
    public function all(): Collection
    {
        return $this->brands();
    }

    /**
     * The existing brands whose name or alias $name would be found within, the way match() finds a brand
     * name within an SMS merchant. Used before naming a new brand: a name caught here would, once made a
     * brand, go on to catch these brands' own future SMS merchants too (and any merchant resembling them).
     * $among stands in for the saved brands, as for match().
     *
     * @param  ?iterable<int, Brand>  $among
     * @return Collection<int, Brand>
     */
    public function caughtBy(string $name, ?iterable $among = null): Collection
    {
        return Collection::make($among ?? $this->brands())->filter(function (Brand $brand) use ($name) {
            foreach ($this->namesOf($brand) as $candidate) {
                if (static::matchLength($name, $candidate) > 0) {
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
     * A brand's name, then its aliases, as match() reads them: read from the model once, until the list is dropped.
     *
     * @return array<int, string>
     */
    public function namesOf(Brand $brand): array
    {
        $this->names ??= new WeakMap;

        return $this->names[$brand] ??= array_map('strval', [$brand->name, ...($brand->aliases ?? [])]);
    }

    /**
     * How much of the SMS merchant a brand name or alias covers, 0 when it doesn't appear.
     */
    private static function matchLength(string $candidate, string $name): int
    {
        if (! isset(self::$patterns[$candidate]) && count(self::$patterns) >= self::MAX_PATTERNS) {
            self::$patterns = [];
        }

        [$pattern, $length] = self::$patterns[$candidate] ??= self::pattern($candidate);

        return $pattern !== null && preg_match($pattern, $name) ? $length : 0;
    }

    /**
     * A name or alias as a pattern, * standing for any text, and how much of a merchant it covers; no pattern
     * when it's only *.
     *
     * @return array{0: ?string, 1: int}
     */
    private static function pattern(string $candidate): array
    {
        $parts = array_values(array_filter(array_map('trim', explode('*', $candidate)), fn ($part) => $part !== ''));

        if ($parts === []) {
            return [null, 0];
        }

        return [
            '/' . implode('.*', array_map(fn ($part) => preg_quote($part, '/'), $parts)) . '/iu',
            array_sum(array_map('mb_strlen', $parts)),
        ];
    }
}
