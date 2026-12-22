<?php

namespace App\Http\Queries\Account\GetAccountsQuery;

use App\Domains\Account\Models\Account;
use App\Http\Resources\AccountResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

readonly class GetAccountsQueryResponse
{
    public function __construct(
        private array $overview
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'currency' => config('hisabi.currency'),
            'net_worth' => $this->overview['net_worth'],
            'groups' => array_map(fn (array $group) => [
                'key' => $group['key'],
                'label' => $group['label'],
                'total' => $group['total'],
                'accounts' => $this->accounts($group['accounts']),
            ], $this->overview['groups']),
            'closed' => $this->accounts($this->overview['closed']),
        ]);
    }

    /**
     * Each account with what its row says besides: its latest gap not marked right ("Off by 23.40") and a card's
     * payment due soon ("2,960.00 due 5 Jan"), null when there's none.
     *
     * @param  Collection<int, Account>  $accounts
     */
    private function accounts(Collection $accounts): array
    {
        $attention = $this->overview['attention'];

        return $accounts->map(function (Account $account) use ($attention) {
            $gap = $attention['off_by'][$account->id] ?? null;

            return [
                ...(new AccountResource($account))->resolve(),
                'off_by' => $gap ? ['difference' => $gap['difference'], 'day' => $gap['day'], 'check_id' => $gap['check_id']] : null,
                'due' => $attention['due'][$account->id] ?? null,
            ];
        })->values()->all();
    }
}
