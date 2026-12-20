<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\PendingImports;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\StatementMatcher;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * What preview_import and apply_import share. Hisabi doesn't read statements: the AI app does, in whatever format
 * the person gave it, and sends each line's day, amount and text, with a brand and category in plain words if it
 * knows them. Hisabi matches the lines against what it has (StatementMatcher) and works out the brand each new
 * one would be added at, the way add_transaction would.
 */
abstract class ImportTool extends WriteTool
{
    public const MAX_LINES = 500;

    // How many transactions an unclear line lists
    public const MAX_CANDIDATES = 5;

    public const NEEDS_A_BRAND = 'No brand: none was given, and its text matches none of Hisabi\'s brands. Give its brand (the merchant in plain words) and preview it again.';

    public function __construct(
        ChangeLog $changes,
        protected readonly StatementMatcher $statements,
        protected readonly PendingImports $imports,
    ) {
        parent::__construct($changes);
    }

    /**
     * What each line is now, by index: matched, new or unclear, with the line's category (null with a problem
     * when it named one Hisabi doesn't have). A new line also has the brand it would be added at, when there's
     * one: an existing brand, or an unsaved one for a name nothing matches (new_brand); or else why it can't be
     * added (problem). Brands earlier new lines would make count for later ones, as they will when they're added.
     * Without brands (when applying, which works each brand out as it adds), only the category's problem is said.
     *
     * Reads the brands, the categories and the transactions around the lines' days once each, however many lines;
     * the rest is in memory: each line's brand against every brand name and alias (BrandMatcher), and its amount
     * against the transactions of about that amount (StatementMatcher).
     *
     * @param  array<int, array{date: string, amount: float, description: string, brand: ?string, category: ?string, note: ?string}>  $lines
     * @param  Collection<int, Category>  $categories  every category
     * @return array<int, array{status: string, transaction: ?Transaction, candidates: array<int, Transaction>, category: ?Category, brand: ?Brand, new_brand: bool, problem: ?string}>
     */
    protected function classify(array $lines, Collection $categories, bool $withBrands = true): array
    {
        $matcher = app(BrandMatcher::class);
        $brands = $matcher->all();
        $categoryOf = [];
        $lineCategories = [];
        $forMatching = [];

        foreach ($lines as $index => $line) {
            $name = $line['category'];
            $lineCategories[$index] = $name === null ? [null, null] : ($categoryOf[mb_strtolower($name)] ??= self::quietly(fn () => $this->categoryNamed($name, 'category', $categories)));

            // The brands the line names, never made: the one its brand is (as add_transaction would take it), and the one its text matches
            $brandIds = [$matcher->match($line['description'], $brands)?->id];
            if ($line['brand'] !== null) {
                $brandIds[] = self::quietly(fn () => $this->existingBrandNamed($line['brand'], $lineCategories[$index][0], $brands, $categories))[0]?->id;
            }

            $forMatching[$index] = ['day' => $line['date'], 'amount' => $line['amount'], 'brand_ids' => array_values(array_unique(array_filter($brandIds)))];
        }

        $results = [];
        $planned = new Collection;

        foreach ($this->statements->match($forMatching) as $index => $match) {
            [$category, $problem] = $lineCategories[$index];
            $result = [...$match, 'category' => $category, 'brand' => null, 'new_brand' => false, 'problem' => $problem];

            if ($withBrands && $match['status'] === StatementMatcher::NEW && $problem === null) {
                [$brand, $result['problem']] = $this->brandToAdd($lines[$index], $category, $brands->concat($planned), $categories);

                if ($brand && ! $brand->exists && ! $planned->containsStrict($brand)) {
                    $planned->push($brand);
                }

                $result['brand'] = $brand;
                $result['new_brand'] = $brand !== null && ! $brand->exists;
            }

            $results[$index] = $result;
        }

        return $results;
    }

    /**
     * The brand a new line would be added at, among $brands, never made here: the brand the app named, as
     * add_transaction takes it (an unsaved one when nothing matches and the name is safe to make), or else the
     * brand the statement's text matches, never one made from it (statement text is noisy: "POS 4411 CORNER SHOP
     * DXB" would make a poor brand). Null with the reason when there's none.
     *
     * @param  array{description: string, brand: ?string}  $line
     * @param  Collection<int, Brand>  $brands
     * @param  Collection<int, Category>  $categories
     * @return array{0: ?Brand, 1: ?string}
     */
    protected function brandToAdd(array $line, ?Category $category, Collection $brands, Collection $categories): array
    {
        if ($line['brand'] === null) {
            [$brand, $problem] = self::quietly(fn () => $this->existingBrandNamed($line['description'], $category, $brands, $categories));

            return [$brand, $problem ?? ($brand ? null : self::NEEDS_A_BRAND)];
        }

        return self::quietly(function () use ($line, $category, $brands, $categories) {
            if ($brand = $this->existingBrandNamed($line['brand'], $category, $brands, $categories)) {
                return $brand;
            }

            $this->refuseUnsafeNewName($line['brand'], $brands);

            return new Brand(['name' => $line['brand']]);
        });
    }

    /**
     * A transaction as an import names it: enough for the person to tell which one it is.
     *
     * @return array{id: int, date: string, amount: float, brand: string, from_sms: bool}
     */
    protected function described(Transaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'date' => $transaction->created_at->format('Y-m-d'),
            'amount' => (float) $transaction->amount,
            'brand' => $transaction->brand?->name ?? AskTool::NO_BRAND,
            'from_sms' => $transaction->sms !== null,
        ];
    }

    /**
     * What $find gives, or why it refused: a line's problem is said with the line, not the whole call's error.
     *
     * @template T
     *
     * @param  Closure(): T  $find
     * @return array{0: ?T, 1: ?string}
     */
    protected static function quietly(Closure $find): array
    {
        try {
            return [$find(), null];
        } catch (ValidationException $e) {
            return [null, collect($e->errors())->flatten()->first()];
        }
    }
}
