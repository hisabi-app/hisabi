<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Account\Models\Account;
use App\Domains\AI\Mcp\Tools\Concerns\DescribesTransactions;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\AI\Services\LookupService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Category\Models\Category;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;

/**
 * What the tools that change Hisabi share. Each write runs through ChangeLog::run(), so it lists in Settings
 * under "Changes made by AI apps", named after the app that made it, and can be undone as a whole.
 */
abstract class WriteTool extends Tool
{
    use DescribesTransactions;

    public function __construct(protected readonly ChangeLog $changes) {}

    // Only for a connection approved for "See and change". tools/call only finds a tool that registers for
    // the connection, so this is checked again on every call, not only when the tools are listed
    public function shouldRegister(Request $request): bool
    {
        return (bool) $request->user()?->tokenCan('mcp:write');
    }

    // The connection's OAuth client, which is the AI app
    protected function clientId(Request $request): ?string
    {
        $token = $request->user()?->currentAccessToken();
        $id = $token instanceof AccessToken ? $token->oauth_client_id : null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    // The app's name as it registered itself, as Settings → AI apps lists it
    protected function app(Request $request): string
    {
        $clientId = $this->clientId($request);
        $name = $clientId ? Passport::client()->newQuery()->whereKey($clientId)->value('name') : null;

        return is_string($name) && $name !== '' ? $name : 'An AI app';
    }

    /**
     * The brand named in plain words, matched the way an SMS merchant is (a brand whose name or alias appears
     * in it), or a new one with that name and no category. Asked of the matcher first rather than trusting
     * wasRecentlyCreated, which a brand the matcher made earlier in the same process still carries.
     *
     * With a category, its own brands are tried first (so "Others" in Transport picks Transport's own
     * catch-all rather than whichever "Others" happens to be oldest). A match found outside the category
     * (no category given, or none of its own brands has that name) is refused when the name also belongs
     * to brands in other categories: Hisabi can't tell which one was meant, and picking one would silently
     * count the amount, and its budget, in the wrong place.
     *
     * @return array{0: Brand, 1: bool} the brand, and whether it's new
     */
    protected function brandNamed(string $name, ?Category $category = null): array
    {
        $matcher = app(BrandMatcher::class);

        if ($brand = $this->existingBrandNamed($name, $category, $matcher->all())) {
            return [$brand, false];
        }

        $this->refuseUnsafeNewName($name, $matcher->all());

        return [$matcher->matchOrCreate($name), true];
    }

    /**
     * The existing brand brandNamed() would take $name for, or null when it would make a new one, read from
     * $brands (oldest first) rather than the database, so a preview can ask it line after line, counting
     * brands it would make too. Refused, like brandNamed(), when the name belongs to brands in several
     * categories; $categories, when given, saves reading their names for that.
     *
     * @param  Collection<int, Brand>  $brands
     * @param  ?Collection<int, Category>  $categories
     */
    protected function existingBrandNamed(string $name, ?Category $category, Collection $brands, ?Collection $categories = null): ?Brand
    {
        if ($category && $brand = $this->categoryOwnBrand($category, $name, $brands)) {
            return $brand;
        }

        if ($brand = app(BrandMatcher::class)->match($name, $brands)) {
            $this->refuseIfShared($brand, $brands, $categories);

            return $brand;
        }

        return null;
    }

    /**
     * The category named in plain words, or null when none was given; refused with the closest names
     * when it isn't clear, the way AskTool::category reads one.
     */
    protected function category(Request $request): ?Category
    {
        if (blank($name = $request->get('category'))) {
            return null;
        }

        return $this->categoryNamed((string) $name);
    }

    /**
     * One category named in plain words, refused under $key with the closest names when it isn't clear.
     * $categories, when given, are every category, read once by a caller that names many.
     *
     * @param  ?Collection<int, Category>  $categories
     */
    protected function categoryNamed(string $name, string $key = 'category', ?Collection $categories = null): Category
    {
        [$category, $closest] = app(LookupService::class)->findCategory($name, $categories);

        if ($category) {
            return $category;
        }

        $this->notFound('category', $name, $closest, $key);
    }

    /**
     * The account given by its name or id (closed ones too), refused under $key with the closest names when it
     * isn't clear. $accounts, when given, are every account, read once by a caller that names many.
     *
     * @param  ?Collection<int, Account>  $accounts
     */
    protected function accountNamed(mixed $value, string $key = 'account', ?Collection $accounts = null): Account
    {
        if ((! is_string($value) && ! is_int($value)) || trim((string) $value) === '') {
            throw ValidationException::withMessages([$key => 'Give the account\'s name or id, from list_accounts.']);
        }

        [$account, $closest] = app(LookupService::class)->findAccount((string) $value, $accounts);

        return $account ?? $this->notFound('account', trim((string) $value), $closest, $key);
    }

    /**
     * Refused under $key when the account is closed: money is recorded on open accounts only ($except, the account a
     * transaction is on already, stays allowed).
     */
    protected function refuseClosed(Account $account, string $key = 'account', ?int $except = null): void
    {
        if ($account->isClosed() && $account->id !== $except) {
            throw ValidationException::withMessages([
                $key => "{$account->name} was closed on {$account->closed_on->toDateString()}; give an open account (list_accounts).",
            ]);
        }
    }

    /**
     * @param  array<int, string>  $closest
     */
    protected function notFound(string $kind, string $name, array $closest, ?string $key = null): never
    {
        $message = "No {$kind} matches \"{$name}\".";

        throw ValidationException::withMessages([
            $key ?? $kind => $closest === [] ? $message : "{$message} The closest: " . implode(', ', $closest) . '.',
        ]);
    }

    /**
     * An exact, case-insensitive name or alias match among one category's own brands.
     *
     * @param  Collection<int, Brand>  $brands
     */
    private function categoryOwnBrand(Category $category, string $name, Collection $brands): ?Brand
    {
        $needle = Str::lower(trim($name));
        $matcher = app(BrandMatcher::class);

        // By name first, from the matcher's copy: reading every brand's own attributes is what a long statement would wait on
        return $brands->first(fn (Brand $brand) => in_array($needle, array_map(Str::lower(...), $matcher->namesOf($brand)), true)
            && $brand->category_id !== null
            && (int) $brand->category_id === (int) $category->id);
    }

    /**
     * Refused when more than one category has a brand of this name ("Others" is in every category).
     *
     * @param  Collection<int, Brand>  $brands
     * @param  ?Collection<int, Category>  $categories
     */
    private function refuseIfShared(Brand $brand, Collection $brands, ?Collection $categories = null): void
    {
        $needle = Str::lower(trim($brand->name));
        $matcher = app(BrandMatcher::class);

        $ids = $brands
            ->filter(fn (Brand $candidate) => Str::lower(trim($matcher->namesOf($candidate)[0])) === $needle && $candidate->category_id !== null)
            ->map(fn (Brand $candidate) => (int) $candidate->category_id)
            ->unique();

        // Read only when the name could be shared, which is rare
        if ($ids->count() < 2) {
            return;
        }

        $names = ($categories ?? Category::query()->whereKey($ids->all())->get())
            ->filter(fn (Category $category) => $ids->contains((int) $category->id))
            ->pluck('name')
            ->sort()
            ->values();

        if ($names->count() > 1) {
            throw ValidationException::withMessages([
                'brand' => "{$brand->name} is in " . $names->join(', ', ' and ') . '; give the category.',
            ]);
        }
    }

    /**
     * Guards a name nothing matched (so brandNamed is about to make it a new brand): short, wildcard-shaped,
     * or close enough to an existing brand's name or alias all risk the new brand catching merchants it was
     * never meant for once the SMS pipeline starts matching against it too, with no way to undo the SMS it
     * then swallows. Existing brands keep matching whatever their length. $brands are the brands it's checked
     * against, oldest first.
     *
     * @param  Collection<int, Brand>  $brands
     */
    protected function refuseUnsafeNewName(string $name, Collection $brands): void
    {
        $trimmed = trim($name);

        if (mb_strlen($trimmed) < 3) {
            throw ValidationException::withMessages([
                'brand' => "\"{$trimmed}\" is too short for a new brand; give the merchant's full name, or an existing brand.",
            ]);
        }

        if (str_contains($trimmed, '*')) {
            throw ValidationException::withMessages([
                'brand' => 'A brand name can\'t contain "*"; give the merchant\'s full name, or an existing brand.',
            ]);
        }

        $caught = app(BrandMatcher::class)->caughtBy($trimmed, $brands);

        if ($caught->isNotEmpty()) {
            $names = $caught->pluck('name')->take(5)->join(', ', ' or ');

            throw ValidationException::withMessages([
                'brand' => "Did you mean {$names}? \"{$trimmed}\" would also match other merchants later; give the merchant's full name, or an existing brand.",
            ]);
        }
    }

    /**
     * Each row's updated_at as the database holds it, by id, read before a service moves rows with a query-builder
     * UPDATE through Eloquent (BrandService moving transactions, CategoryService leaving brands without a category, AccountService leaving
     * transactions without an account),
     * which stamps updated_at on every row it moves.
     *
     * @param  class-string<Model>  $model
     * @return array<int, mixed>
     */
    protected function stamps(string $model, string $column, array $values): array
    {
        $instance = new $model;

        return DB::table($instance->getTable())->whereIn($column, $values)->pluck($instance->getUpdatedAtColumn(), $instance->getKeyName())->all();
    }

    /**
     * Records the updated_at that UPDATE stamped on the rows in $before (from stamps(), limited to the rows it moved),
     * as a column change, so undo gives each row its own back and the database is exactly as it was.
     *
     * @param  class-string<Model>  $model
     * @param  array<int, mixed>  $before
     */
    protected function recordStamps(ChangeRecorder $change, string $model, array $before): void
    {
        if ($before === []) {
            return;
        }

        $instance = new $model;
        $column = $instance->getUpdatedAtColumn();

        // One UPDATE stamped them all alike
        $change->columnChanged($model, $column, $before, DB::table($instance->getTable())->where($instance->getKeyName(), array_key_first($before))->value($column));
    }

    // Said with every new brand: it has no category yet, like one a new SMS merchant makes
    protected function newBrandNote(Brand $brand): string
    {
        return "{$brand->name} is a new brand without a category. It shows in Needs you for the owner to pick one, "
            . 'and until then its transactions count in no total.';
    }

    /**
     * The change a write made, for undo_change; null when it changed nothing (and so isn't in the log).
     *
     * @return ?array{group: string, summary: string}
     */
    protected function change(?string $group, string $summary): ?array
    {
        return $group ? ['group' => $group, 'summary' => $summary] : null;
    }

    /**
     * The answer as JSON (structured, and as text for apps that only read text), always with the currency.
     *
     * @param  array<string, mixed>  $result
     */
    protected function answer(array $result): ResponseFactory
    {
        return Response::structured([...$result, 'currency' => config('hisabi.currency')]);
    }
}
