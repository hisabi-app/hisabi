<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Mcp\Tools\Concerns\DescribesTransactions;
use App\Domains\AI\Services\LookupService;
use App\Domains\Transaction\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('find_transactions')]
#[Title('Find transactions')]
#[Description(
    'Finds transactions, with their ids for changing or deleting one: by text (in the brand name or the note), brand, category, '
    . 'kind of money, account, amount and days, latest or largest first. Each comes with its day, amount, brand, category, kind, '
    . 'account, direction (out or in on its account) and note; with how many matched in all. Use "No brand" as the brand for '
    . 'transactions whose brand was deleted, and "none" as the account for those on no account. A side of a transfer between the '
    . 'owner\'s accounts (never spending or income) has "Transfer" for its brand and comes with its transfer: its id, label (Transfer, '
    . 'Card payment or Loan payment), the accounts it went from and to, the other side\'s id, and whether it\'s still waiting for that '
    . 'side or to an account the owner doesn\'t track (untracked); kind "transfer" lists only those, "standard" every other.'
)]
#[IsReadOnly]
class FindTransactions extends AskTool
{
    use DescribesTransactions;

    private const MAX_ROWS = 100;

    // Amounts are stored to a thousandth; anything within half of one is the same amount
    private const HALF_A_THOUSANDTH = 0.0005;

    public function schema(JsonSchema $schema): array
    {
        return [
            'text' => $schema->string()->description('Words in the brand name or the note, any case.'),
            'brand' => $schema->string()->description('A brand (merchant) name, or "No brand".'),
            'category' => $schema->string()->description('A category name.'),
            'type' => $schema->string()->enum(array_keys(LookupService::TYPES))->description('The kind of money. Every kind by default.'),
            'account' => $schema->string()->description('An account\'s name or id (list_accounts), or "none" for transactions on no account.'),
            'kind' => $schema->string()->enum([Transaction::TRANSFER, Transaction::STANDARD])->description('transfer for the sides of transfers between the owner\'s accounts only, standard for every other transaction. Both by default.'),
            'amount' => $schema->number()->description('An exact amount.'),
            'min_amount' => $schema->number()->description('The smallest amount.'),
            'max_amount' => $schema->number()->description('The largest amount.'),
            'from' => $schema->string()->description('First day, YYYY-MM-DD.'),
            'to' => $schema->string()->description('Last day, YYYY-MM-DD, counted in full; today by default, and never later.'),
            'sort' => $schema->string()->enum(['latest', 'largest'])->description('Newest first (latest, the default) or biggest first (largest).'),
            'limit' => $schema->integer()->min(1)->max(self::MAX_ROWS)->description('How many to list, 20 by default.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $types = array_keys(LookupService::TYPES);
        $request->validate([
            'text' => ['nullable', 'string', 'max:255'],
            'brand' => ['nullable', 'string'],
            'category' => ['nullable', 'string'],
            'type' => ['nullable', Rule::in($types)],
            'amount' => ['nullable', 'numeric'],
            'min_amount' => ['nullable', 'numeric'],
            'max_amount' => ['nullable', 'numeric'],
            'sort' => ['nullable', 'in:latest,largest'],
            'kind' => ['nullable', Rule::in([Transaction::TRANSFER, Transaction::STANDARD])],
        ], [
            'type.in' => 'The type is one of ' . implode(', ', $types) . '.',
            'kind.in' => 'The kind is transfer or standard.',
            'numeric' => 'Amounts are numbers, like 45.5.',
            'sort.in' => 'Sort is latest or largest.',
        ]);

        [$from, $to] = $this->days($request);
        $text = $request->string('text')->trim()->value();
        $noBrand = Str::lower(trim((string) $request->get('brand'))) === Str::lower(self::NO_BRAND);
        $category = $this->category($request);
        $brand = $noBrand ? null : $this->brand($request);
        $type = $request->string('type')->value();
        $account = $this->accountFilter($request);
        $amount = $request->get('amount');
        $kind = $request->string('kind')->value();
        $limit = $this->limit($request, 20, self::MAX_ROWS);

        $query = Transaction::query()
            ->when($text !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('note', 'like', "%{$text}%")
                ->orWhereHas('brand', fn (Builder $brand) => $brand->where('name', 'like', "%{$text}%"))))
            ->when($noBrand, fn (Builder $query) => $query->whereNull('brand_id')->where('kind', Transaction::STANDARD))
            ->when($brand, fn (Builder $query) => $query->where('brand_id', $brand->id))
            ->when($category, fn (Builder $query) => $query->whereHas('brand', fn (Builder $brand) => $brand->where('category_id', $category->id)))
            ->when($type !== '', fn (Builder $query) => $query->whereHas('brand.category', fn (Builder $category) => $category->where('type', LookupService::TYPES[$type])))
            ->when($kind !== '', fn (Builder $query) => $query->where('kind', $kind))
            ->when($account !== null, fn (Builder $query) => $account === self::NO_ACCOUNT
                ? $query->whereNull('account_id')
                : $query->where('account_id', $account->id))
            ->when(filled($amount), fn (Builder $query) => $query->whereBetween('amount', [(float) $amount - self::HALF_A_THOUSANDTH, (float) $amount + self::HALF_A_THOUSANDTH]))
            ->when(filled($request->get('min_amount')), fn (Builder $query) => $query->where('amount', '>=', (float) $request->get('min_amount') - self::HALF_A_THOUSANDTH))
            ->when(filled($request->get('max_amount')), fn (Builder $query) => $query->where('amount', '<=', (float) $request->get('max_amount') + self::HALF_A_THOUSANDTH))
            ->when($from, fn (Builder $query) => $query->where('created_at', '>=', $from))
            ->where('created_at', '<=', $to);

        $rows = (clone $query)
            ->with(['brand.category', 'account'])
            ->orderByDesc($request->get('sort') === 'largest' ? 'amount' : 'created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
        // What each leg's transfer is drawn from, for all of them at once (none without legs)
        Transaction::loadTransfers($rows);

        return $this->answer([
            // Counted only when the list was cut short
            'count' => $rows->count() < $limit ? $rows->count() : $query->count(),
            'transactions' => $rows->map(fn (Transaction $transaction) => $this->row($transaction))->all(),
        ]);
    }

    /**
     * From the start of the first day, if given, to the end of the last, which is never past today.
     *
     * @return array{?Carbon, Carbon}
     */
    private function days(Request $request): array
    {
        $from = $this->day($request, 'from');
        $request->validate(['to' => ['nullable', 'string', 'date_format:Y-m-d']], ['to' => 'Dates must be YYYY-MM-DD, like 2026-01-31.']);
        $to = min($request->string('to')->value() ?: $this->lastDay(), $this->lastDay());

        if ($from !== null && $from > $to) {
            throw ValidationException::withMessages(['from' => 'The first day is after the last one.']);
        }

        return [
            $from !== null ? Carbon::createFromFormat('Y-m-d', $from)->startOfDay() : null,
            Carbon::createFromFormat('Y-m-d', $to)->endOfDay(),
        ];
    }
}
