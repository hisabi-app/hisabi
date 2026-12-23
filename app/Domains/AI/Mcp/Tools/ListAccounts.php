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
    'Every account the owner keeps in Hisabi (current, savings, cash, credit card, investment, property, other or loan), open ones first: '
    . 'its id (for the account tools, and the account of a transaction), name, kind, group (Cash and bank, Cards, Investments, Property, '
    . 'Other assets or Loans; other assets are fees paid ahead, deposits or money lent, counted in net worth only), currency, balance now as its bank shows it '
    . '(what it holds, or for a card or a loan what\'s owed: is_debt says which), in its own currency, and balance_main, the same in the '
    . 'owner\'s main currency (the answer\'s currency) at today\'s rate (null while its currency has no rate, when it\'s left out of net '
    . 'worth), the card and account numbers its SMS carry, the card\'s '
    . 'limit, statement and due days, whether it\'s left out of net worth, and the day it closed (null while open). An open account '
    . 'also says off_by when its bank said a different balance than Hisabi adds up to in the last 60 days (the latest: day, the '
    . 'bank\'s and Hisabi\'s balance, bank minus Hisabi) and due when a card\'s payment is due within 5 days (amount and day), '
    . 'each null otherwise.'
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
        // Every balance in one go, and what needs a look: a fixed number of queries however many accounts
        $accounts = $this->accounts->all();
        $attention = $this->accounts->attention($accounts->reject(fn (Account $account) => $account->isClosed()));

        return $this->answer([
            'accounts' => $accounts->map(function (Account $account) use ($attention) {
                $gap = $attention['off_by'][$account->id] ?? null;

                return [
                    ...$this->accountRow($account),
                    'off_by' => $gap ? ['day' => $gap['day'], 'bank' => $gap['bank'], 'hisabi' => $gap['app'], 'difference' => $gap['difference']] : null,
                    'due' => isset($attention['due'][$account->id]) ? ['amount' => $attention['due'][$account->id]['amount'], 'on' => $attention['due'][$account->id]['on']] : null,
                ];
            })->all(),
        ]);
    }
}
