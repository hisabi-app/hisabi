<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Account\Models\Account;
use App\Domains\Account\Services\AccountService;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandService;
use App\Domains\Category\Services\CategoryService;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transfer\Services\TransferService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('move_brand_to_account')]
#[Title('Move a savings or investment brand into an account')]
#[Description(
    'Turns a savings or investment brand\'s transactions (a brand whose category\'s type is savings or investment; list_brands) into '
    . 'transfers on one of the owner\'s accounts, usually a savings or investment one (list_accounts): with accounts, money put aside is '
    . 'money moved into an account, not a category. Each one becomes a side of a transfer there: a positive amount money in (put '
    . 'aside), a negative one money out (taken back), in the account\'s currency at its day\'s rate. other says where the money came '
    . 'from: "untracked" (an account the owner doesn\'t track; best for old history), "waiting" (left for the owner to say, as Needs '
    . 'you\'s "Where did it come from?", one by one), or another account by name or id (linked to the one side waiting there, or the one '
    . 'transaction there without a category, that fits it within 4 days; else that side is made there). A transaction already on another '
    . 'account stays there as that side, whatever other says. Spending and income don\'t change. A goal over the brand\'s category that '
    . 'holds nothing else switches to tracking the account instead, so its progress carries over; one that still holds other money '
    . 'stays over categories and simply counts less. Call it first with preview: true and show the person what would move; nothing '
    . 'changes then. The change is logged and can be undone with undo_change.'
)]
#[IsDestructive(false)]
class MoveBrandToAccount extends TidyTool
{
    // Created rows are recorded this many at a time, read whole
    private const RECORD_CHUNK = 500;

    public function __construct(
        ChangeLog $changes,
        BrandService $brands,
        CategoryService $categories,
        private readonly TransferService $transfers,
        private readonly AccountService $accounts,
    ) {
        parent::__construct($changes, $brands, $categories);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The brand\'s id, from list_brands. Or give brand instead.'),
            'brand' => $schema->string()->description('The brand\'s name, when no id is given.'),
            'account' => $schema->string()->description('The account they move into: its name or id, from list_accounts. An open one.')->required(),
            'other' => $schema->string()->description('Where the money came from: "untracked", "waiting", or another open account\'s name or id.')->required(),
            'preview' => $schema->boolean()->description('True to see what would move, changing nothing.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate([
            'account' => ['required'],
            'other' => ['required', 'string', 'max:255'],
            'preview' => ['nullable', 'boolean'],
        ], [
            'account.required' => 'Give the account they move into, by name or id (list_accounts).',
            'other.required' => 'Say where the money came from: "untracked", "waiting", or another account by name or id.',
            'other.string' => 'Say where the money came from: "untracked", "waiting", or another account by name or id.',
            'other.max' => 'other is "untracked", "waiting", or another account by name or id.',
            'preview.boolean' => 'preview is true or false.',
        ]);

        $brand = $this->brandFrom($request);
        $account = $this->accountNamed($request->get('account'));
        $this->refuseClosed($account);
        [$other, $from] = $this->otherSide(trim($request->string('other')->value()), $account);

        $preview = $this->transfers->previewMove($brand->id, $account->id, $other);
        $counts = $this->counts($preview);
        $where = $this->whereFrom($from, $other);
        $goals = $this->describeGoals($preview['goals'], $account, $brand);

        if ($request->boolean('preview')) {
            return $this->answer(array_filter([
                'preview' => true,
                'brand' => ['id' => $brand->id, 'name' => $brand->name, 'category' => $brand->category?->name],
                'account' => $account->name,
                'other' => $where,
                'would_move' => $counts,
                'goals' => $goals !== [] ? $goals : null,
                'next' => $preview['count'] === 0
                    ? "{$brand->name} has no transactions; there's nothing to move."
                    : 'Nothing changed yet. Show the person what would move; call again without preview to move them.',
            ], fn ($value) => $value !== null));
        }

        if ($preview['count'] === 0) {
            throw ValidationException::withMessages(['brand' => "{$brand->name} has no transactions; there's nothing to move."]);
        }

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), function (ChangeRecorder $change) use ($brand, $account, $other) {
            $moved = $this->transfers->moveBrand($brand->id, $account->id, $other);

            $change->rowsChanged(Transaction::class, $moved['changed']);
            $this->recordCreated($change, 'transactions', $moved['created_transactions']);
            $this->recordCreated($change, 'transfers', $moved['created_transfers']);
            $change->rowsDeleted('goal_category', $moved['goal_category_removed']);
            $change->rowsCreated('goal_account', $moved['goal_account_created']);

            return [
                'moved' => $moved,
                'summary' => 'Moved ' . self::counted($moved['moved'], "{$brand->name} transaction") . " into {$account->name} as transfers",
                'group' => $change->group(),
            ];
        });

        $after = $this->accounts->find($account->id);

        return $this->answer(array_filter([
            'moved' => $counts,
            'linked' => $result['moved']['linked'],
            'made' => $result['moved']['made'],
            'other' => $where,
            'account' => [
                'id' => $after->id,
                'name' => $after->name,
                'kind' => $after->kind,
                'currency' => $after->currency,
                // What it holds now, or for a card or a loan what's owed, in its own currency
                'balance' => $after->shown(),
                'balance_main' => $after->shownMain(),
            ],
            'goals' => $goals !== [] ? $goals : null,
            'note' => "{$brand->name} has no transactions now; its old ones are transfers on {$account->name}, each keeping {$brand->name} "
                . 'on its transfer, so unlink_transfer gives it back exactly as it was.',
            'change' => $this->change($result['group'], $result['summary']),
        ], fn ($value) => $value !== null));
    }

    /**
     * What other says: waiting, untracked, or another open account (refused under other when it's the account they move
     * into, or closed).
     *
     * @return array{0: string|int, 1: ?Account} what TransferService takes, and the account when it's one
     */
    private function otherSide(string $other, Account $account): array
    {
        $word = Str::lower($other);

        if (in_array($word, [TransferService::WAITING, TransferService::UNTRACKED], true)) {
            return [$word, null];
        }

        $from = $this->accountNamed($other, 'other');
        $this->refuseClosed($from, 'other');

        if ($from->id === $account->id) {
            throw ValidationException::withMessages(['other' => "{$account->name} is the account they move into. Give the account the money came from, \"untracked\" or \"waiting\"."]);
        }

        return [$from->id, $from];
    }

    // "an account the owner doesn't track", "waiting for the owner to say", "Everyday"
    private function whereFrom(?Account $from, string|int $other): string
    {
        return match (true) {
            $from !== null => $from->name,
            $other === TransferService::UNTRACKED => TransferTool::UNTRACKED,
            default => 'waiting for the owner to say (Needs you asks, one by one)',
        };
    }

    /**
     * "Rainy fund tracks Rainy day from now on." / "Rainy fund counts less: Saving still holds other money.": what
     * each goal over the brand's category becomes (previewMove()'s own goals), in the owner's words.
     *
     * @param  array<int, array{id: int, name: string, becomes: string}>  $goals
     * @return array<int, string>
     */
    private function describeGoals(array $goals, Account $account, Brand $brand): array
    {
        return array_map(fn (array $goal) => $goal['becomes'] === 'account'
            ? "{$goal['name']} tracks {$account->name} from now on."
            : "{$goal['name']} counts less: {$brand->category?->name} still holds other money.", $goals);
    }

    /**
     * The preview, in the tools' words.
     *
     * @param  array{count: int, into: array{count: int, total: float}, out_of: array{count: int, total: float}, earliest: ?string, latest: ?string, already_on_accounts: int}  $preview
     * @return array<string, mixed>
     */
    private function counts(array $preview): array
    {
        return [
            'transactions' => $preview['count'],
            // Money put aside, and taken back, in the main currency (the answer's currency)
            'into_account' => $preview['into'],
            'out_of_account' => $preview['out_of'],
            'first_day' => $preview['earliest'],
            'last_day' => $preview['latest'],
            // On another account already: their other side is made on that account, whatever other says
            'already_on_other_accounts' => $preview['already_on_accounts'],
        ];
    }

    /**
     * Rows the move made, each read whole (as the database holds them), so undo removes exactly them.
     *
     * @param  array<int, int>  $ids
     */
    private function recordCreated(ChangeRecorder $change, string $table, array $ids): void
    {
        foreach (array_chunk($ids, self::RECORD_CHUNK) as $chunk) {
            $change->rowsCreated($table, DB::table($table)->whereIn('id', $chunk)->orderBy('id')->get()->all());
        }
    }
}
