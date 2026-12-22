<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Account\Models\Account;
use App\Domains\AI\Services\LookupService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Category\Models\Category;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * What the Ask tools share: reading dates, kinds of money and names the way the kiosk's lookup tools do
 * (YYYY-MM-DD, never past today; a name that isn't clear comes back with the closest ones), and answering
 * with the currency. A problem with the input is a ValidationException, which the AI app gets as an error.
 */
abstract class AskTool extends Tool
{
    public const NO_BRAND = 'No brand';

    // What the account filters take for transactions on no account
    public const NO_ACCOUNT = 'none';

    public function __construct(protected readonly LookupService $lookup) {}

    // Only for a connection that may see, which every approval grants ("See only", or with "See and change")
    public function shouldRegister(Request $request): bool
    {
        return (bool) $request->user()?->tokenCan('mcp:read');
    }

    /**
     * @return array<string, mixed>
     */
    protected function dateSchema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->description('First day, YYYY-MM-DD.')->required(),
            'to' => $schema->string()->description('Last day, YYYY-MM-DD, counted in full. Days after today count up to today.')->required(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function subjectSchema(JsonSchema $schema, bool $brand = true): array
    {
        return array_filter([
            'type' => $schema->string()->enum(array_keys(LookupService::TYPES))
                ->description('The kind of money, expenses by default. Ignored when a category or brand is given.'),
            'category' => $schema->string()->description('A category name.'),
            'brand' => $brand ? $schema->string()->description('A brand (merchant) name.') : null,
        ]);
    }

    /**
     * From the start of the first day to the end of the last, never past today.
     *
     * @return array{Carbon, Carbon}
     */
    protected function range(Request $request): array
    {
        $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
        ], [
            'required' => 'Give both days, from and to, as YYYY-MM-DD.',
            'date_format' => 'Dates must be YYYY-MM-DD, like 2026-01-31.',
        ]);

        $from = Carbon::createFromFormat('Y-m-d', $request->string('from')->value())->startOfDay();
        $to = Carbon::createFromFormat('Y-m-d', $request->string('to')->value())->endOfDay()->min(now()->endOfDay());

        if ($from->gt($to)) {
            throw ValidationException::withMessages(['from' => 'The first day is after the last one, or in the future.']);
        }

        return [$from, $to];
    }

    protected function type(Request $request): string
    {
        $request->validate(['type' => ['nullable', Rule::in(array_keys(LookupService::TYPES))]], [
            'in' => 'The type is one of ' . implode(', ', array_keys(LookupService::TYPES)) . '.',
        ]);

        return $request->string('type')->value() ?: 'expenses';
    }

    protected function category(Request $request): ?Category
    {
        if (blank($name = $request->get('category'))) {
            return null;
        }

        [$category, $closest] = $this->lookup->findCategory((string) $name);

        return $category ?? $this->notFound('category', $name, $closest);
    }

    protected function brand(Request $request): ?Brand
    {
        if (blank($name = $request->get('brand'))) {
            return null;
        }

        // Resolve the category too, so "Others" in Transport doesn't pick Groceries' older one
        [$brand, $closest] = $this->lookup->findBrand((string) $name, $this->category($request));

        return $brand ?? $this->notFound('brand', $name, $closest);
    }

    /**
     * The account given as `account` (its name or id; closed ones too), NO_ACCOUNT for transactions on no account,
     * or null when none was given; refused with the closest names when it isn't clear.
     */
    protected function accountFilter(Request $request): Account|string|null
    {
        $value = $request->get('account');

        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        if (! is_string($value) && ! is_int($value)) {
            throw ValidationException::withMessages(['account' => 'Give the account\'s name or id (list_accounts), or "none".']);
        }

        $value = trim((string) $value);

        if (strtolower($value) === self::NO_ACCOUNT) {
            return self::NO_ACCOUNT;
        }

        [$account, $closest] = $this->lookup->findAccount($value);

        return $account ?? $this->notFound('account', $value, $closest);
    }

    /**
     * What a figure is of, by the names Hisabi knows them by (which may differ from what was asked).
     * A category or brand brings its own kind of money; a brand without a category has none.
     *
     * @return array<string, string>
     */
    protected function subject(?string $type, ?Category $category, ?Brand $brand): array
    {
        // The category asked for wins when both are given, since the total is filtered to it
        $own = $category ?? $brand?->category;

        return array_filter([
            'brand' => $brand?->name,
            'category' => $own?->name,
            'type' => $brand || $category ? array_search($own?->type, LookupService::TYPES, true) : $type,
        ], fn ($value) => is_string($value) && $value !== '');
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

    protected function limit(Request $request, int $default, int $max): int
    {
        $request->validate(['limit' => ['nullable', 'integer', 'min:1', "max:{$max}"]]);

        return (int) ($request->get('limit') ?? $default);
    }

    /**
     * @param  array<int, string>  $closest
     */
    private function notFound(string $kind, mixed $name, array $closest): never
    {
        $message = "No {$kind} matches \"{$name}\".";

        throw ValidationException::withMessages([
            $kind => $closest === [] ? $message : "{$message} The closest: " . implode(', ', $closest) . '.',
        ]);
    }
}
