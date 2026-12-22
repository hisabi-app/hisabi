<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Services\AccountService;
use App\Domains\AI\Mcp\Tools\Concerns\DescribesAccounts;
use App\Domains\AI\Services\LookupService;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_accounts')]
#[Title('List accounts')]
#[Description(
    'Every account the owner keeps in Hisabi (current, savings, cash, credit card, investment, property or loan), open ones first: '
    . 'its id (for the account tools, and the account of a transaction), name, kind, group, currency, balance now as its bank shows it '
    . '(what it holds, or for a card or a loan what\'s owed: is_debt says which), the card and account numbers its SMS carry, the card\'s '
    . 'limit, statement and due days, whether it\'s left out of net worth, and the day it closed (null while open).'
)]
#[IsReadOnly]
class ListAccounts extends AskTool
{
    use DescribesAccounts;

    public function __construct(LookupService $lookup, private readonly AccountService $accounts)
    {
        parent::__construct($lookup);
    }

    public function handle(Request $request): ResponseFactory
    {
        // Every balance in one go: three queries however many accounts
        return $this->answer([
            'accounts' => $this->accounts->all()->map(fn (Account $account) => $this->accountRow($account))->all(),
        ]);
    }
}
