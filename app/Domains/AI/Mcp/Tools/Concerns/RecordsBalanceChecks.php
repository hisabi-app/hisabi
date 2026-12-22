<?php

namespace App\Domains\AI\Mcp\Tools\Concerns;

use App\Domains\Account\Models\BalanceCheck;
use App\Domains\AI\Services\ChangeRecorder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Recording what moving transactions did to the balance checks read from their SMS (BalanceReader::follow(): moved
 * with them, removed, or read now), so undo puts each back exactly: read them before the write, record after it.
 */
trait RecordsBalanceChecks
{
    /**
     * The checks read from these transactions' SMS, as they are before a write, by id.
     *
     * @param  array<int, int>  $transactionIds
     * @return Collection<int, BalanceCheck>
     */
    protected function smsChecksOf(array $transactionIds): Collection
    {
        return $transactionIds === []
            ? new Collection
            : BalanceCheck::query()->where('source', BalanceCheck::SMS)->whereIn('transaction_id', $transactionIds)->orderBy('id')->get()->keyBy('id');
    }

    /**
     * Records how the checks read from these transactions' SMS changed since $before (smsChecksOf() before the write):
     * each one made, changed (moved to another account) or removed.
     *
     * @param  Collection<int, BalanceCheck>  $before
     * @param  array<int, int>  $transactionIds
     */
    protected function recordSmsChecks(ChangeRecorder $change, Collection $before, array $transactionIds): void
    {
        $after = $this->smsChecksOf($transactionIds);

        foreach ($before as $id => $check) {
            if (! $after->has($id)) {
                $change->deleted($check);
            } elseif ($after[$id]->getAttributes() != $check->getAttributes()) {
                $change->updated($after[$id], $check->getAttributes());
            }
        }

        foreach ($after as $id => $check) {
            if (! $before->has($id)) {
                $change->created($check);
            }
        }
    }
}
