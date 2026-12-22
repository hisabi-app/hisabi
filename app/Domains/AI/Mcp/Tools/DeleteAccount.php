<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Services\AccountService;
use App\Domains\AI\Mcp\Tools\Contracts\ConfirmsDelete;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\AI\Services\PendingDeletes;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('delete_account')]
#[Title('Delete an account: first step')]
#[Description(
    'The first of two steps to delete an account, given by its id (from list_accounts) or name. It deletes nothing: it answers with what '
    . 'would go and a confirmation id. Ask the person; only if they agree, call confirm_delete with that id. Its transactions stay, on no '
    . 'account (Needs you lists them, and they count in spending and income as before), its balance checks go, and goals that track it '
    . 'stop tracking it. To stop using an '
    . 'account but keep its history, use close_account instead. The id works once, within ' . PendingDeletes::MINUTES . ' minutes.'
)]
// Nothing changes until confirm_delete, which is the step an app should ask about
#[IsReadOnly]
class DeleteAccount extends AccountTool implements ConfirmsDelete
{
    public const KIND = 'account';

    public function __construct(ChangeLog $changes, AccountService $accounts, private readonly PendingDeletes $deletes)
    {
        parent::__construct($changes, $accounts);
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->whichSchema($schema);
    }

    public function handle(Request $request): ResponseFactory
    {
        $account = $this->accountFrom($request)->loadCount(['transactions', 'checks']);

        $what = $this->describeAccount($account);
        $pending = $this->deletes->hold(self::KIND, $account->id, $what, $request->user()->getAuthIdentifier(), $this->clientId($request));
        $count = (int) $account->transactions_count;

        return $this->answer([
            'would_delete' => $what,
            'account' => $this->accountRow($this->accounts->find($account->id)),
            'leaves' => $count === 0
                ? 'It has no transactions.'
                : ($count === 1 ? 'Its transaction stays' : "Its {$count} transactions stay") . ', on no account: Needs you lists them, '
                    . 'and they count in spending and income as before.',
            'confirmation_id' => $pending['id'],
            'expires_at' => $pending['expires_at']->toIso8601String(),
            'next' => 'Nothing is deleted yet. Ask the person whether to delete ' . $what . '; only if they agree, call confirm_delete '
                . 'with this confirmation_id. It works once, within ' . PendingDeletes::MINUTES . ' minutes.',
        ]);
    }

    /**
     * Deletes the account, if it's still what the person agreed to delete. Its row is read whole first; AccountService::delete()
     * leaves its transactions on no account and returns its checks and goal_account rows whole, so undo brings the account back
     * with its id, puts every transaction back on it, its checks back with theirs and it back on its goals.
     */
    public function confirm(int $id, string $what, ChangeRecorder $change): array
    {
        $account = Account::query()->withCount(['transactions', 'checks'])->find($id)
            ?? throw ValidationException::withMessages(['confirmation_id' => 'That account has been deleted already.']);

        if (($now = $this->describeAccount($account)) !== $what) {
            throw ValidationException::withMessages(['confirmation_id' => "That account has changed since: it's now {$now}. "
                . 'Nothing was deleted; call delete_account again, so the person agrees to what would go now.']);
        }

        $row = Account::query()->findOrFail($id);
        $stamps = $this->stamps(Transaction::class, 'account_id', [$id]);
        $deleted = $this->accounts->delete($id);

        $change->columnChanged(Transaction::class, 'account_id', array_fill_keys($deleted['transaction_ids'], $id), null);
        $this->recordStamps($change, Transaction::class, array_intersect_key($stamps, array_flip($deleted['transaction_ids'])));
        // Back after the account, which they belong to
        $change->rowsDeleted('balance_checks', $deleted['checks']);
        $change->rowsDeleted('goal_account', $deleted['goal_account']);
        // Last, so undo brings the account back before it puts its transactions on it again
        $change->deleted($row);

        $count = count($deleted['transaction_ids']);

        return [
            'deleted' => $what,
            'summary' => "Deleted the account {$account->name}" . match ($count) {
                0 => '',
                1 => ' (1 transaction is now on no account)',
                default => " ({$count} transactions are now on no account)",
            },
        ];
    }

    // "the account Everyday (current), with 12 transactions and 2 balance checks": what the person agrees to delete
    private function describeAccount(Account $account): string
    {
        return 'the account ' . $this->accountName($account) . ', with ' . self::counted((int) $account->transactions_count, 'transaction')
            . ' and ' . self::counted((int) $account->checks_count, 'balance check');
    }
}
