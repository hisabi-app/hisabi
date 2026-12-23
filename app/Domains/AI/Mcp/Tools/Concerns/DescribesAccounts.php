<?php

namespace App\Domains\AI\Mcp\Tools\Concerns;

use App\Domains\Account\Models\Account;

/**
 * How the account tools answer with an account: one row shape for list_accounts and every account write.
 */
trait DescribesAccounts
{
    /**
     * An account with its balance, as the bank shows it. Load it through the Ledger first (AccountService::find(), all()).
     *
     * @return array<string, mixed>
     */
    protected function accountRow(Account $account): array
    {
        return [
            'id' => $account->id,
            'name' => $account->name,
            'kind' => $account->kind,
            'group' => Account::GROUP_LABELS[$account->group()],
            'currency' => $account->currency,
            // What it holds, or for a card or a loan what's owed, in its own currency
            'balance' => $account->shown(),
            // The same in the main currency (the answer's currency) at today's rate; null while its currency has no rate
            'balance_main' => $account->shownMain(),
            'is_debt' => $account->isDebt(),
            // The card and account numbers its SMS carry, as they show them
            'numbers' => array_values(array_map('strval', $account->numbers ?? [])),
            'credit_limit' => $account->credit_limit,
            'statement_day' => $account->statement_day,
            'due_day' => $account->due_day,
            'exclude_from_totals' => (bool) $account->exclude_from_totals,
            'closed_on' => $account->closed_on?->toDateString(),
        ];
    }

    // "Everyday (current)", "Visa (credit card)", "Rent deposit (other asset)": an account in a summary
    protected function accountName(Account $account): string
    {
        return "{$account->name} (" . (Account::KIND_WORDS[$account->kind] ?? str_replace('_', ' ', $account->kind)) . ')';
    }
}
