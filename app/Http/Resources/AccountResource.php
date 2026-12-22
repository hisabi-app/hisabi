<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An account with its balance; the Ledger must have worked it out (Ledger::withBalances(), AccountService).
 */
class AccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'kind' => $this->kind,
            'group' => $this->group(),
            'currency' => $this->currency,
            'numbers' => array_values(array_map('strval', $this->numbers ?? [])),
            'is_debt' => $this->isDebt(),
            'valued_by_hand' => $this->isValuedByHand(),
            // Asset-style, what it adds to net worth (a debt is negative)
            'balance' => $this->balance(),
            // What the screen shows: held, or owed for a debt, in its own currency
            'shown' => $this->shown(),
            // shown in the main currency at today's rate (the same for an account in it); null with no rate at all,
            // when it's left out of net worth and the group totals
            'balance_main' => $this->shownMain(),
            // One unit of its currency in the main one today (1 for the main currency); null with no rate at all
            'rate' => $this->rate(),
            'credit_limit' => $this->credit_limit,
            'available' => $this->available(),
            'statement_day' => $this->statement_day,
            'due_day' => $this->due_day,
            'exclude_from_totals' => $this->exclude_from_totals,
            'closed_on' => $this->closed_on?->toDateString(),
            'position' => $this->position,
            'has_checks' => $this->hasChecks(),
        ];
    }
}
