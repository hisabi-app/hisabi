<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Transaction\Models\Transaction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('transactions')]
#[Title('Latest or largest transactions')]
#[Description(
    'The latest or largest transactions in a period, each with its date, brand, amount, account, direction (out or in on its account) '
    . 'and note: spending by default, or income, savings or investment, optionally for one category or brand, and one account ("none" '
    . 'for those on no account). With how many there were in all and their total. Transfers between the owner\'s accounts are never '
    . 'spending or income, so they aren\'t listed here: find_transactions with kind transfer lists them.'
)]
#[IsReadOnly]
class Transactions extends AskTool
{
    private const MAX_ROWS = 50;

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->dateSchema($schema),
            'sort' => $schema->string()->enum(['latest', 'largest'])->description('Newest first (latest, the default) or biggest first (largest).'),
            ...$this->subjectSchema($schema),
            'account' => $schema->string()->description('An account\'s name or id (list_accounts), or "none" for transactions on no account.'),
            'limit' => $schema->integer()->min(1)->max(self::MAX_ROWS)->description('How many to list, 10 by default.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate(['sort' => ['nullable', 'in:latest,largest']], ['sort' => 'Sort is latest or largest.']);

        [$from, $to] = $this->range($request);
        $type = $this->type($request);
        $category = $this->category($request);
        $brand = $this->brand($request);
        $sort = $request->string('sort')->value() ?: 'latest';
        $account = $this->accountFilter($request);

        $result = $this->lookup->transactionList($from, $to, $type, $category, $brand, $sort, $this->limit($request, 10, self::MAX_ROWS), $account);
        // The kiosk leaves notes out; AI apps may read them, loaded for all the rows at once
        $notes = Transaction::query()->whereIn('id', $result['rows']->pluck('id'))->pluck('note', 'id');

        return $this->answer([
            ...$this->subject($type, $category, $brand),
            ...($account === null ? [] : ['account' => $account === self::NO_ACCOUNT ? self::NO_ACCOUNT : $account->name]),
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'count' => $result['count'],
            'total' => $result['total'],
            'transactions' => $result['rows']->map(fn (array $row) => [
                'id' => $row['id'],
                'date' => $row['date'],
                'brand' => $row['brand'] ?? self::NO_BRAND,
                'amount' => $row['amount'],
                'account' => $row['account'],
                'direction' => $row['direction'],
                'note' => $notes[$row['id']] ?? null,
            ])->all(),
        ]);
    }
}
