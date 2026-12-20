<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Mcp\Tools\Concerns\DescribesTransactions;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\LookupService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Category\Models\Category;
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

        if ($category && $brand = $this->categoryOwnBrand($category, $name)) {
            return [$brand, false];
        }

        if ($brand = $matcher->match($name)) {
            $this->refuseIfShared($brand);

            return [$brand, false];
        }

        $this->refuseUnsafeNewName($name, $matcher);

        return [$matcher->matchOrCreate($name), true];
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

    // One category named in plain words, refused under $key with the closest names when it isn't clear
    protected function categoryNamed(string $name, string $key = 'category'): Category
    {
        [$category, $closest] = app(LookupService::class)->findCategory($name);

        if ($category) {
            return $category;
        }

        $this->notFound('category', $name, $closest, $key);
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

    // An exact, case-insensitive name or alias match among one category's own brands
    private function categoryOwnBrand(Category $category, string $name): ?Brand
    {
        $needle = Str::lower(trim($name));

        return Brand::query()->where('category_id', $category->id)->get()
            ->first(fn (Brand $brand) => Str::lower($brand->name) === $needle
                || collect($brand->aliases ?? [])->contains(fn ($alias) => Str::lower((string) $alias) === $needle));
    }

    // Refused when more than one category has a brand of this name ("Others" is in every category)
    private function refuseIfShared(Brand $brand): void
    {
        $needle = Str::lower(trim($brand->name));

        $categories = Category::query()->with('brands')->get()
            ->filter(fn (Category $category) => $category->brands->contains(fn (Brand $candidate) => Str::lower(trim($candidate->name)) === $needle))
            ->pluck('name')
            ->sort()
            ->values();

        if ($categories->count() > 1) {
            throw ValidationException::withMessages([
                'brand' => "{$brand->name} is in " . $categories->join(', ', ' and ') . '; give the category.',
            ]);
        }
    }

    /**
     * Guards a name nothing matched (so brandNamed is about to make it a new brand): short, wildcard-shaped,
     * or close enough to an existing brand's name or alias all risk the new brand catching merchants it was
     * never meant for once the SMS pipeline starts matching against it too, with no way to undo the SMS it
     * then swallows. Existing brands keep matching whatever their length.
     */
    private function refuseUnsafeNewName(string $name, BrandMatcher $matcher): void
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

        $caught = $matcher->caughtBy($trimmed);

        if ($caught->isNotEmpty()) {
            $names = $caught->pluck('name')->take(5)->join(', ', ' or ');

            throw ValidationException::withMessages([
                'brand' => "Did you mean {$names}? \"{$trimmed}\" would also match other merchants later; give the merchant's full name, or an existing brand.",
            ]);
        }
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
