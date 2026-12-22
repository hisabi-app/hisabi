<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\Account\Models\Account;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\PendingImports;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Domains\Transaction\Services\StatementMatcher;
use App\Http\Resources\TransferSummary;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What preview_import and apply_import share. Hisabi doesn't read statements: the AI app does, in whatever format
 * the person gave it, and sends each line's day, amount and text, with a brand and category in plain words if it
 * knows them, which way the money moved, and the other account of a transfer. Hisabi matches the lines against what
 * the statement's account has, and what's on no account (StatementMatcher), and works out the brand each new one
 * would be added at, the way add_transaction would, or the other side of a transfer.
 */
abstract class ImportTool extends WriteTool
{
    public const MAX_LINES = 500;

    // How many transactions an unclear line lists
    public const MAX_CANDIDATES = 5;

    // What a line's transfer_to or transfer_from says for an account the owner doesn't track
    public const UNTRACKED = 'untracked';

    public const NEEDS_A_BRAND = 'No brand: none was given, and its text matches none of Hisabi\'s brands. Give its brand (the merchant in plain words) and preview it again.';

    public function __construct(
        ChangeLog $changes,
        protected readonly StatementMatcher $statements,
        protected readonly PendingImports $imports,
    ) {
        parent::__construct($changes);
    }

    /**
     * What each line is now, by index: matched, new or unclear, with the line's category (null with a problem
     * when it named one Hisabi doesn't have). A new line also has the brand it would be added at, when there's
     * one: an existing brand, or an unsaved one for a name nothing matches (new_brand); or else why it can't be
     * added (problem). Brands earlier new lines would make count for later ones, as they will when they're added.
     * Without brands (when applying, which works each brand out as it adds), only the category's problem is said.
     * A new transfer line has no brand: its transfer is the other side's account (null for one the owner doesn't
     * track) and the way the money moved on the statement's, or else the problem.
     *
     * Reads the brands, the categories and the transactions around the lines' days once each, however many lines
     * ($accounts are every account, read once by the caller); the rest is in memory: each line's brand against every
     * brand name and alias (BrandMatcher), and its amount against the transactions of about that amount
     * (StatementMatcher): the statement's $account's and those on no account, or every one without an account. A
     * transfer line's own account is resolved quietly here too (transferAccountId()) and passed along, so
     * StatementMatcher only lets it cleanly claim the leg it could really be, never another transfer's (B2).
     *
     * @param  array<int, array{date: string, amount: float, description: string, brand: ?string, category: ?string, note: ?string, direction?: ?string, transfer_to?: ?string, transfer_from?: ?string}>  $lines
     * @param  Collection<int, Category>  $categories  every category
     * @param  Collection<int, Account>  $accounts  every account
     * @return array<int, array{status: string, transaction: ?Transaction, candidates: array<int, Transaction>, category: ?Category, brand: ?Brand, new_brand: bool, transfer: ?array{account: ?Account, direction: string}, problem: ?string}>
     */
    protected function classify(array $lines, Collection $categories, ?Account $account, Collection $accounts, bool $withBrands = true): array
    {
        $matcher = app(BrandMatcher::class);
        $brands = $matcher->all();
        $categoryOf = [];
        $lineCategories = [];
        $forMatching = [];

        foreach ($lines as $index => $line) {
            $name = $line['category'];
            $lineCategories[$index] = $name === null ? [null, null] : ($categoryOf[mb_strtolower($name)] ??= self::quietly(fn () => $this->categoryNamed($name, 'category', $categories)));
            $isTransfer = self::transferName($line) !== null;

            // The brands the line names, never made: the one its brand is (as add_transaction would take it), and the
            // one its text matches. A transfer names none: its text ("TRANSFER TO 0042") is no merchant
            $brandIds = $isTransfer ? [] : [$matcher->match($line['description'], $brands)?->id];
            if ($line['brand'] !== null) {
                $brandIds[] = self::quietly(fn () => $this->existingBrandNamed($line['brand'], $lineCategories[$index][0], $brands, $categories))[0]?->id;
            }

            // Resolved quietly, from $accounts already in hand (no extra query): which existing leg the line may
            // cleanly claim (B2), never another transfer's of the same amount and day. Unresolved (a name Hisabi
            // doesn't have) matches only a leg still waiting; transferFor() says why once a NEW line needs one.
            [$transferAccountId, $untracked] = $isTransfer ? $this->transferAccountId($line, $account, $accounts) : [null, false];

            $forMatching[$index] = [
                'day' => $line['date'],
                'amount' => $line['amount'],
                'brand_ids' => array_values(array_unique(array_filter($brandIds))),
                'direction' => $line['direction'] ?? null,
                'transfer' => $isTransfer,
                'transfer_account_id' => $transferAccountId,
                'untracked' => $untracked,
            ];
        }

        $results = [];
        $planned = new Collection;

        foreach ($this->statements->match($forMatching, $account?->id) as $index => $match) {
            [$category, $problem] = $lineCategories[$index];
            $result = [...$match, 'category' => $category, 'brand' => null, 'new_brand' => false, 'transfer' => null, 'problem' => $problem];

            if ($match['status'] === StatementMatcher::NEW && $forMatching[$index]['transfer']) {
                [$result['transfer'], $result['problem']] = $this->transferFor($lines[$index], $account, $accounts);
                $results[$index] = $result;

                continue;
            }

            if ($withBrands && $match['status'] === StatementMatcher::NEW && $problem === null) {
                [$brand, $result['problem']] = $this->brandToAdd($lines[$index], $category, $brands->concat($planned), $categories);

                if ($brand && ! $brand->exists && ! $planned->containsStrict($brand)) {
                    $planned->push($brand);
                }

                $result['brand'] = $brand;
                $result['new_brand'] = $brand !== null && ! $brand->exists;
            }

            $results[$index] = $result;
        }

        return $results;
    }

    /**
     * The brand a new line would be added at, among $brands, never made here: the brand the app named, as
     * add_transaction takes it (an unsaved one when nothing matches and the name is safe to make), or else the
     * brand the statement's text matches, never one made from it (statement text is noisy: "POS 4411 CORNER SHOP
     * DXB" would make a poor brand). Null with the reason when there's none.
     *
     * @param  array{description: string, brand: ?string}  $line
     * @param  Collection<int, Brand>  $brands
     * @param  Collection<int, Category>  $categories
     * @return array{0: ?Brand, 1: ?string}
     */
    protected function brandToAdd(array $line, ?Category $category, Collection $brands, Collection $categories): array
    {
        if ($line['brand'] === null) {
            [$brand, $problem] = self::quietly(fn () => $this->existingBrandNamed($line['description'], $category, $brands, $categories));

            return [$brand, $problem ?? ($brand ? null : self::NEEDS_A_BRAND)];
        }

        return self::quietly(function () use ($line, $category, $brands, $categories) {
            if ($brand = $this->existingBrandNamed($line['brand'], $category, $brands, $categories)) {
                return $brand;
            }

            $this->refuseUnsafeNewName($line['brand'], $brands);

            return new Brand(['name' => $line['brand']]);
        });
    }

    /**
     * The other side of a new transfer line: the account it names (by name or id, from $accounts; open, and not the
     * statement's own) or null for untracked, and which way the money moved on the statement's account; or why it
     * can't be added.
     *
     * @param  array{transfer_to?: ?string, transfer_from?: ?string}  $line
     * @param  Collection<int, Account>  $accounts
     * @return array{0: ?array{account: ?Account, direction: string}, 1: ?string}
     */
    protected function transferFor(array $line, ?Account $account, Collection $accounts): array
    {
        $name = self::transferName($line);
        $direction = filled($line['transfer_to'] ?? null) ? Transaction::OUT : Transaction::IN;

        if ($account === null) {
            return [null, 'A transfer goes on the statement\'s account: give account (list_accounts) and preview it again.'];
        }

        if (mb_strtolower($name) === self::UNTRACKED) {
            return [['account' => null, 'direction' => $direction], null];
        }

        [$other, $problem] = self::quietly(fn () => $this->accountNamed($name, 'account', $accounts));

        if ($other === null) {
            return [null, $problem];
        }

        if ($other->isClosed()) {
            return [null, "{$other->name} was closed on {$other->closed_on->toDateString()}; a transfer is recorded between open accounts."];
        }

        if ($other->id === $account->id) {
            return [null, "{$other->name} is the statement's own account; a transfer moves money between two accounts. Give the other one, or untracked."];
        }

        return [['account' => $other, 'direction' => $direction], null];
    }

    /**
     * The account id a transfer line's other side quietly resolves to, for StatementMatcher (B2): open, not the
     * statement's own; null, with $untracked true, for "untracked"; null, $untracked false, for a name Hisabi
     * doesn't have, closed, or the statement's own account itself — transferFor() says why once a NEW line needs
     * one, so the same checks are repeated rather than shared, kept quiet here (matching never raises an error).
     *
     * @param  array{transfer_to?: ?string, transfer_from?: ?string}  $line
     * @param  Collection<int, Account>  $accounts
     * @return array{0: ?int, 1: bool}
     */
    private function transferAccountId(array $line, ?Account $account, Collection $accounts): array
    {
        $name = self::transferName($line);

        if ($name === null) {
            return [null, false];
        }

        if (mb_strtolower($name) === self::UNTRACKED) {
            return [null, true];
        }

        [$other] = self::quietly(fn () => $this->accountNamed($name, 'account', $accounts));

        if ($other === null || $other->isClosed() || ($account !== null && $other->id === $account->id)) {
            return [null, false];
        }

        return [$other->id, false];
    }

    /**
     * The other account a line names as transfer_to or transfer_from, or null for a line that isn't a transfer.
     *
     * @param  array{transfer_to?: ?string, transfer_from?: ?string}  $line
     */
    protected static function transferName(array $line): ?string
    {
        $name = $line['transfer_to'] ?? $line['transfer_from'] ?? null;

        return filled($name) ? (string) $name : null;
    }

    /**
     * Matched transactions on no account that $account can't take: a side of a transfer whose other side is on it
     * already, or matched too (both sides of one transfer never sit on one account). One query, and none without such
     * a side.
     *
     * @param  array<int, array{status: string, transaction: ?Transaction}>  $results
     * @return array<int, true> by transaction id
     */
    protected function legsKeptOff(array $results, Account $account): array
    {
        $ids = collect($results)
            ->filter(fn (array $result) => $result['status'] === StatementMatcher::MATCHED && $result['transaction']->isLeg() && $result['transaction']->account_id === null)
            ->map(fn (array $result) => $result['transaction']->id)
            ->values()
            ->all();

        if ($ids === []) {
            return [];
        }

        $kept = [];
        $transfers = DB::table('transfers')
            ->leftJoin('transactions as o', 'o.id', '=', 'transfers.out_transaction_id')
            ->leftJoin('transactions as i', 'i.id', '=', 'transfers.in_transaction_id')
            ->where(fn ($query) => $query->whereIn('transfers.out_transaction_id', $ids)->orWhereIn('transfers.in_transaction_id', $ids))
            ->get(['transfers.out_transaction_id', 'transfers.in_transaction_id', 'o.account_id as out_account_id', 'i.account_id as in_account_id']);

        foreach ($transfers as $transfer) {
            $out = in_array((int) $transfer->out_transaction_id, $ids, true);
            $in = in_array((int) $transfer->in_transaction_id, $ids, true);

            if ($out && ($in || (int) $transfer->in_account_id === $account->id)) {
                $kept[(int) $transfer->out_transaction_id] = true;
            }

            if ($in && ($out || (int) $transfer->out_account_id === $account->id)) {
                $kept[(int) $transfer->in_transaction_id] = true;
            }
        }

        return $kept;
    }

    /**
     * The way a new line's money moves on the account: the line's own direction, or else in for an income brand and
     * out for the rest, as add_transaction takes it.
     *
     * @param  array{direction?: ?string}  $line
     */
    protected static function directionOf(array $line, ?Category $brandCategory): string
    {
        return $line['direction'] ?? Transaction::directionFor($brandCategory?->type);
    }

    /**
     * A transaction as an import names it: enough for the person to tell which one it is. With the statement's
     * $account, the account it's on: that one, or none.
     *
     * @return array{id: int, date: string, amount: float, brand: string, from_sms: bool, account?: ?string}
     */
    protected function described(Transaction $transaction, ?Account $account = null): array
    {
        return [
            'id' => $transaction->id,
            'date' => $transaction->created_at->format('Y-m-d'),
            'amount' => (float) $transaction->amount,
            'brand' => $transaction->isLeg() ? TransferSummary::TRANSFER : ($transaction->brand?->name ?? AskTool::NO_BRAND),
            'from_sms' => $transaction->sms !== null,
            // Only the statement's account's own transactions and those on no account are matched
            ...($account === null ? [] : ['account' => $transaction->account_id === null ? null : $account->name]),
        ];
    }

    /**
     * What $find gives, or why it refused: a line's problem is said with the line, not the whole call's error.
     *
     * @template T
     *
     * @param  Closure(): T  $find
     * @return array{0: ?T, 1: ?string}
     */
    protected static function quietly(Closure $find): array
    {
        try {
            return [$find(), null];
        } catch (ValidationException $e) {
            return [null, collect($e->errors())->flatten()->first()];
        }
    }
}
