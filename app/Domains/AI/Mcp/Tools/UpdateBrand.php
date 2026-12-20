<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('update_brand')]
#[Title('Change a brand')]
#[Description(
    'Renames a brand, adds or removes its aliases, or moves it to another category; give the brand by id (from list_brands) or name, '
    . 'and only what changes. A new name follows Hisabi\'s brand names: the merchant, not the branch ("Eppco", not "EPPCO SITE 1063"), '
    . 'Title Case with official stylings kept, the brand people know, never one too short or generic. A name that would also catch another '
    . 'brand\'s SMS is refused: merge them with merge_brands instead. Aliases are other text that matches the brand in an SMS merchant, '
    . 'with * for any text in between ("LIFE * PHY" for "1462 LIFE 135 PHY"); add one when the SMS doesn\'t contain the brand\'s clean name, '
    . 'or its next SMS makes a new brand. Each alias needs at least 3 letters or digits, since a short one would catch unrelated merchants. '
    . 'A category\'s "Others" brand keeps its name. The change is logged and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class UpdateBrand extends TidyTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The brand\'s id, from list_brands. Or give brand instead.'),
            'brand' => $schema->string()->description('The brand\'s name, when no id is given.'),
            'name' => $schema->string()->description('A new, clean name for it.'),
            'add_aliases' => $schema->array()->items($schema->string())->description('Aliases to add, like ["CORNER SHP"].'),
            'remove_aliases' => $schema->array()->items($schema->string())->description('Aliases to remove, as list_brands gives them.'),
            'category' => $schema->string()->description('The category to move it to, by name.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $aliases = 'Give aliases as a list of text, like ["CORNER SHP"].';
        $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'add_aliases' => ['nullable', 'array', 'list', 'max:' . Brand::MAX_ALIASES],
            'add_aliases.*' => ['required', 'string', 'max:' . Brand::MAX_ALIAS_LENGTH],
            'remove_aliases' => ['nullable', 'array', 'list'],
            'remove_aliases.*' => ['required', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
        ], [
            'name.string' => 'The name is text, like "Corner Shop".',
            'name.max' => 'The name is too long; 255 characters at most.',
            'add_aliases.array' => $aliases,
            'add_aliases.list' => $aliases,
            'add_aliases.max' => 'A brand has at most ' . Brand::MAX_ALIASES . ' aliases.',
            'add_aliases.*.required' => 'An alias is empty.',
            'add_aliases.*.string' => $aliases,
            'add_aliases.*.max' => 'An alias is too long; ' . Brand::MAX_ALIAS_LENGTH . ' characters at most.',
            'remove_aliases.array' => $aliases,
            'remove_aliases.list' => $aliases,
            'remove_aliases.*.required' => 'An alias to remove is empty.',
            'remove_aliases.*.string' => $aliases,
            'remove_aliases.*.max' => 'An alias to remove is too long; 255 characters at most.',
            'category.string' => 'Give the category by name, like "Groceries".',
            'category.max' => 'The category name is too long; 255 characters at most.',
        ]);

        $brand = $this->brandFrom($request);
        $name = filled($request->get('name')) ? trim($request->string('name')->value()) : null;
        $add = collect($request->get('add_aliases') ?? [])->map(fn ($alias) => trim((string) $alias));
        $remove = collect($request->get('remove_aliases') ?? [])->map(fn ($alias) => trim((string) $alias));
        $category = filled($request->get('category')) ? $this->categoryNamed(trim($request->string('category')->value())) : null;

        if ($name === null && $add->isEmpty() && $remove->isEmpty() && $category === null) {
            throw ValidationException::withMessages(['name' => 'Give at least one of name, add_aliases, remove_aliases or category to change.']);
        }

        $rename = $name !== null && $name !== $brand->name ? $name : null;

        if ($rename !== null) {
            $this->refuseUnsafeRename($brand, $rename);
        }

        [$aliasesAfter, $added, $removed] = $this->aliasesAfter($brand, $rename ?? $brand->name, $add, $remove);
        $move = $category && (int) $category->id !== (int) $brand->category_id ? $category : null;

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($brand, $rename, $aliasesAfter, $move, $added, $removed) {
            $before = Brand::query()->findOrFail($brand->id)->getAttributes();

            if ($rename === null && $aliasesAfter === null && $move === null) {
                return ['brand' => $brand, 'summary' => '', 'group' => null];
            }

            $updated = $this->brands->update($brand->id, name: $rename, categoryId: $move?->id, aliases: $aliasesAfter);
            $change->updated($updated, $before);

            return [
                'brand' => $updated->load('category'),
                'summary' => $this->summary($brand->name, $updated->name, $added, $removed, $move?->name),
                'group' => $change->group(),
            ];
        });

        return $this->answer(array_filter([
            'brand' => $this->brandRow($result['brand']),
            'changed' => $result['group'] !== null,
            'note' => $rename !== null ? $this->unmatchedNote($brand->name, $result['brand']) : null,
            'change' => $this->change($result['group'], $result['summary']),
        ], fn ($value) => $value !== null));
    }

    /**
     * The same rules as a new brand's name (WriteTool::refuseUnsafeNewName), said for a rename: short, wildcard-shaped,
     * or found inside another brand's name or alias, a name would catch merchants it was never meant for. The brand's
     * own name and aliases don't count, and another brand with the very name is refused too.
     */
    private function refuseUnsafeRename(Brand $brand, string $name): void
    {
        $this->refuseOthers($brand, 'renamed', 'name');

        if (Str::lower($name) === Str::lower(Brand::OTHERS)) {
            throw ValidationException::withMessages(['name' => '"' . Brand::OTHERS . '" is the name of each category\'s catch-all brand; give the merchant\'s name.']);
        }

        if (mb_strlen($name) < 3) {
            throw ValidationException::withMessages(['name' => "\"{$name}\" is too short for a brand name: it would catch other merchants' SMS. Give the merchant's full name, like \"du Telecom\"."]);
        }

        if (str_contains($name, '*')) {
            throw ValidationException::withMessages(['name' => 'A brand name can\'t contain "*"; that\'s for aliases (add_aliases).']);
        }

        $taken = Brand::query()->whereKeyNot($brand->id)->get(['id', 'name'])
            ->first(fn (Brand $other) => Str::lower(trim($other->name)) === Str::lower($name));

        if ($taken) {
            throw ValidationException::withMessages(['name' => "Another brand is already named {$taken->name} (id {$taken->id}); merge_brands makes them one."]);
        }

        $caught = app(BrandMatcher::class)->caughtBy($name)->reject(fn (Brand $other) => $other->is($brand));

        if ($caught->isNotEmpty()) {
            $names = self::names($caught->map(fn (Brand $other) => "{$other->name} (id {$other->id})"));

            throw ValidationException::withMessages([
                'name' => "\"{$name}\" would also catch the SMS of {$names}, whose name or alias contains it. "
                    . 'Merge them into this brand first with merge_brands, or give a fuller name.',
            ]);
        }
    }

    /**
     * The brand's aliases once $remove are taken away and $add put on, and which ones really went and came;
     * null for the aliases when they stay as they are. Refused, changing nothing, for an alias that would catch
     * unrelated merchants, that another brand already has, or past what the brand dialog can save.
     *
     * @param  Collection<int, string>  $add
     * @param  Collection<int, string>  $remove
     * @return array{0: ?array<int, string>, 1: Collection<int, string>, 2: Collection<int, string>}
     */
    private function aliasesAfter(Brand $brand, string $name, Collection $add, Collection $remove): array
    {
        $current = collect($brand->aliases ?? [])->map(fn ($alias) => (string) $alias)->values();
        $lower = fn (string $alias) => Str::lower($alias);

        if (($both = $add->map($lower)->intersect($remove->map($lower)))->isNotEmpty()) {
            throw ValidationException::withMessages(['remove_aliases' => "\"{$both->first()}\" is both added and removed; give it once."]);
        }

        $removed = collect();

        foreach ($remove as $alias) {
            $found = $current->search(fn (string $existing) => $lower(trim($existing)) === $lower($alias));

            if ($found === false) {
                $has = $current->isEmpty() ? 'It has none.' : 'Its aliases: ' . $current->join(', ') . '.';

                throw ValidationException::withMessages(['remove_aliases' => "{$brand->name} has no alias \"{$alias}\". {$has}"]);
            }

            $removed->push($current[$found]);
            $current->forget($found);
        }

        $others = $add->isEmpty() ? collect() : Brand::query()->whereKeyNot($brand->id)->get(['id', 'name', 'aliases']);
        $added = collect();

        foreach ($add as $alias) {
            $this->refuseUnsafeAlias($alias);

            $known = $current->concat($added)->push($name)->map(fn ($known) => $lower(trim($known)));

            if ($known->contains($lower($alias))) {
                continue;
            }

            $owner = $others->first(fn (Brand $other) => collect([$other->name, ...($other->aliases ?? [])])
                ->contains(fn ($text) => $lower(trim((string) $text)) === $lower($alias)));

            if ($owner) {
                throw ValidationException::withMessages([
                    'add_aliases' => "\"{$alias}\" already matches {$owner->name} (id {$owner->id}); to make them one brand, use merge_brands.",
                ]);
            }

            // Not an exact match above, but still found inside another brand's name or alias: it would go on to catch that brand's own SMS too
            $caught = app(BrandMatcher::class)->caughtBy($alias)->reject(fn (Brand $other) => $other->is($brand));

            if ($caught->isNotEmpty()) {
                $names = self::names($caught->map(fn (Brand $other) => "{$other->name} (id {$other->id})"));

                throw ValidationException::withMessages([
                    'add_aliases' => "\"{$alias}\" would also catch the SMS of {$names}, whose name or alias contains it. "
                        . 'Merge them into this brand first with merge_brands, or give a fuller alias.',
                ]);
            }

            $added->push($alias);
        }

        $after = $current->concat($added)->values();

        if ($after->count() > Brand::MAX_ALIASES) {
            throw ValidationException::withMessages([
                'add_aliases' => "{$brand->name} would have {$after->count()} aliases, more than the " . Brand::MAX_ALIASES
                    . ' the brand dialog can save. Remove some, or cover several with one wildcard alias, like "LIFE * PHY".',
            ]);
        }

        return [$added->isEmpty() && $removed->isEmpty() ? null : $after->all(), $added, $removed];
    }

    // An alias is matched inside every SMS merchant, so one that's short or all wildcards would catch unrelated merchants
    private function refuseUnsafeAlias(string $alias): void
    {
        if (trim($alias, ' *') === '') {
            throw ValidationException::withMessages(['add_aliases' => "\"{$alias}\" is only wildcards: it would match every SMS."]);
        }

        // Split exactly as BrandMatcher::matchLength does: letters spread across pieces that never sit together (e.g. "AL * CO") must not add up to 3
        $pieces = array_values(array_filter(array_map('trim', explode('*', $alias)), fn ($piece) => $piece !== ''));
        $longest = $pieces === [] ? 0 : max(array_map(fn ($piece) => preg_match_all('/[\p{L}\p{N}]/u', $piece), $pieces));

        if ($longest < 3) {
            throw ValidationException::withMessages([
                'add_aliases' => "\"{$alias}\" is too short for an alias: it would catch other merchants' SMS. Give at least 3 letters or digits together, like the merchant's name in its SMS.",
            ]);
        }

        // The brand dialog joins aliases with ", " and splits them back on commas, so this one would become two
        if (str_contains($alias, ',')) {
            throw ValidationException::withMessages(['add_aliases' => "\"{$alias}\" has a comma, which the brand dialog would split into two aliases; use * instead."]);
        }
    }

    // Said when the old name, often a merchant's SMS text, no longer finds the renamed brand
    private function unmatchedNote(string $oldName, Brand $brand): ?string
    {
        if (app(BrandMatcher::class)->match($oldName)?->is($brand)) {
            return null;
        }

        return "\"{$oldName}\" no longer matches {$brand->name}. If its SMS read like that, the next one would make a new brand: "
            . 'add an alias that matches them (add_aliases), with * for the part that changes, like "LIFE * PHY".';
    }

    /**
     * "Renamed CORNER SHOP LLC to Corner Shop", "Corner Shop now also matches CORNER SHP", "Moved Corner Shop to Groceries",
     * joined with semicolons when a call changed several of these.
     *
     * @param  Collection<int, string>  $added
     * @param  Collection<int, string>  $removed
     */
    private function summary(string $oldName, string $name, Collection $added, Collection $removed, ?string $category): string
    {
        return collect([
            $oldName !== $name ? "Renamed {$oldName} to {$name}" : null,
            $added->isNotEmpty() ? "{$name} now also matches " . self::names($added) : null,
            $removed->isNotEmpty() ? "{$name} no longer matches " . self::names($removed) : null,
            $category !== null ? "Moved {$name} to {$category}" : null,
        ])->filter()->join('; ');
    }
}
