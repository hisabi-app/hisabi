<?php

namespace App\Domains\AI\Services;

use App\Domains\AI\Exceptions\CannotUndoChange;
use App\Domains\Currency\Services\ExchangeRates;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

/**
 * Every change an AI app makes through the MCP server, kept so it can be listed and undone.
 * One change is one tool call: a summary activity ("Added 45.00 at Carrefour") plus one
 * activity per row it wrote (or per batch of plain table rows, such as budget_category's),
 * tied together by a group id in their properties.
 */
class ChangeLog
{
    public const LOG = 'mcp';

    // What points at each table: undo never leaves a row pointing at nothing
    // (a leg's transfer too: removing a leg another change linked since would null the FK and leave the other leg
    // one-sided or paid down for nothing; a transfer the same change made is removed first, by REMOVAL_ORDER)
    private const REFERENCES = [
        'transactions' => [['sms', 'transaction_id'], ['balance_checks', 'transaction_id'], ['transfers', 'out_transaction_id'], ['transfers', 'in_transaction_id']],
        'brands' => [['transactions', 'brand_id']],
        'categories' => [['brands', 'category_id'], ['budget_category', 'category_id'], ['goal_category', 'category_id']],
        'budgets' => [['budget_category', 'budget_id']],
        'accounts' => [['transactions', 'account_id'], ['balance_checks', 'account_id'], ['goal_account', 'account_id']],
        // A balance check read from an SMS since points at it
        'sms' => [['balance_checks', 'sms_id']],
    ];

    // Rows a change created are removed children first, so their parents are free to go (a check read from an SMS
    // before the SMS, whose delete would empty its sms_id)
    private const REMOVAL_ORDER = ['balance_checks', 'sms', 'transfers', 'transfer_dismissals', 'budget_category', 'goal_category', 'goal_account', 'transactions', 'budgets', 'brands', 'categories', 'accounts'];

    // What each table's rows point at: undo refuses rather than bring a row back, or leave one,
    // pointing at a parent that's gone (no foreign key enforces this at the database level)
    private const PARENTS = [
        'transactions' => ['brand_id' => 'brands', 'account_id' => 'accounts'],
        'brands' => ['category_id' => 'categories'],
        'sms' => ['transaction_id' => 'transactions'],
        'budget_category' => ['budget_id' => 'budgets', 'category_id' => 'categories'],
        'goal_category' => ['goal_id' => 'goals', 'category_id' => 'categories'],
        'goal_account' => ['goal_id' => 'goals', 'account_id' => 'accounts'],
        'balance_checks' => ['account_id' => 'accounts', 'transaction_id' => 'transactions', 'sms_id' => 'sms'],
        'transfers' => ['out_transaction_id' => 'transactions', 'in_transaction_id' => 'transactions'],
        'transfer_dismissals' => ['out_transaction_id' => 'transactions', 'in_transaction_id' => 'transactions'],
    ];

    // Parents a real foreign key enforces: checked before a row is written back as well, or the write itself
    // would fail with no reason to give
    private const FOREIGN_KEYS = [
        'transactions' => ['account_id'],
        'balance_checks' => ['account_id', 'transaction_id', 'sms_id'],
        'transfers' => ['out_transaction_id', 'in_transaction_id'],
        'transfer_dismissals' => ['out_transaction_id', 'in_transaction_id'],
    ];

    // Columns a unique index keeps to one row each: a leg is on one transfer at most, an SMS gives one balance check
    // at most (read again onto another account since, say). Checked before a row is written back, so undo says why
    // rather than failing on the index
    private const UNIQUE = [
        'transfers' => ['out_transaction_id', 'in_transaction_id'],
        'balance_checks' => ['sms_id'],
    ];

    // Columns the app works out from others, and fills on its own later (a transaction's base_amount, once its
    // currency's rate arrives): never a reason to refuse an undo, and worked out again once undo has written
    private const DERIVED = ['base_amount'];

    // A table whose rows aren't a model each: two rows with the same values in these columns count the
    // same thing twice (no unique index stops it), so undo refuses to restore a row that would make a pair
    private const SAME_ROW = [
        'budget_category' => ['budget_id', 'category_id'],
        'goal_category' => ['goal_id', 'category_id'],
        'goal_account' => ['goal_id', 'account_id'],
    ];

    /**
     * Runs one change in a transaction and records it as $summary, made by $app.
     * $write gets a ChangeRecorder to record each row it creates, updates or deletes.
     * $summary may be a closure, given what $write returned, when it depends on what was written
     * ("Added 2 SMS, 1 transaction").
     */
    public function run(string|Closure $summary, string $app, Closure $write): mixed
    {
        return DB::transaction(function () use ($summary, $app, $write) {
            $group = (string) Str::uuid();
            $recorder = new ChangeRecorder($group);
            $result = $write($recorder);

            if ($recorder->hasChanges()) {
                activity(self::LOG)
                    ->event('change')
                    ->withProperties(['group' => $group, 'app' => $app])
                    ->log($summary instanceof Closure ? $summary($result) : $summary);
            }

            return $result;
        });
    }

    /**
     * The latest changes, newest first, one activity each: description is the summary,
     * properties hold the group, the app and undone_at once it's undone.
     */
    public function latest(int $limit = 20): Collection
    {
        return Activity::inLog(self::LOG)->forEvent('change')->latest('id')->limit($limit)->get();
    }

    // One change by its group, as latest() lists it, or null when it isn't in the log
    public function find(string $group): ?Activity
    {
        return Activity::inLog(self::LOG)->forEvent('change')->where('properties->group', $group)->first();
    }

    /**
     * Puts back what one change did, or changes nothing and says why it can't:
     * a row it wrote has changed since, or something else now uses a row it created.
     */
    public function undo(string $group): Activity
    {
        return DB::transaction(function () use ($group) {
            $summary = Activity::inLog(self::LOG)->forEvent('change')->where('properties->group', $group)->lockForUpdate()->first();

            if (! $summary) {
                throw new CannotUndoChange('That change isn’t in the log.');
            }

            if ($summary->getProperty('undone_at')) {
                throw new CannotUndoChange('That change has already been undone.');
            }

            $rows = Activity::inLog(self::LOG)
                ->where('properties->group', $group)
                ->where('event', '!=', 'change')
                ->orderByDesc('id')
                ->get();

            // The transfers this change made, which go when it's undone: a transaction it turned into a leg of one of
            // them may go back to being an ordinary one, but not a leg of a transfer made since
            $transfers = $this->createdIds($rows, 'transfers');

            // Updates, deletes and column changes go back in reverse order, then deleted plain rows come back
            // (after the models, so the parents they point at, like a budget, are back first), then created rows are removed
            $written = [];
            foreach ($rows->whereNotIn('event', ['created', 'rows-created', 'rows-deleted']) as $row) {
                $written = array_merge($written, match ($row->event) {
                    'updated' => $this->undoUpdate($row),
                    'deleted' => $this->undoDelete($row),
                    'column-changed' => $this->undoColumnChange($row),
                    'rows-changed' => $this->undoRowsChanged($row, $transfers),
                });
            }

            foreach ($rows->where('event', 'rows-deleted') as $row) {
                $written = array_merge($written, $this->undoRowsDeleted($row));
            }

            $this->removeCreated($rows->whereIn('event', ['created', 'rows-created']));

            // Checked once everything is written, not per step: a merge that restores a deleted brand
            // and moves transactions back to it must pass whichever of those two was recorded first
            $this->assertParentsExist($written);

            // The transactions written back take their amount in the main currency from where they are now (an
            // account written back with the query builder is read afresh)
            $transactions = collect($written)->where('table', 'transactions')->pluck('id')->all();
            if ($transactions !== []) {
                $rates = app(ExchangeRates::class);
                $rates->forgetAccounts();
                $rates->refresh($transactions);
            }

            $summary->properties = $summary->properties->put('undone_at', now()->toIso8601String());
            $summary->save();

            return $summary;
        });
    }

    // Values as the model held them and as the database returns them: 45.5 and "45.500" are the same amount
    public static function same(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        if (is_bool($a) || is_bool($b)) {
            return (bool) $a === (bool) $b;
        }

        if (is_numeric($a) && is_numeric($b)) {
            return abs((float) $a - (float) $b) < 0.000001;
        }

        // MySQL re-encodes JSON in its own normal form (e.g. a space after each comma), so two JSON
        // values that decode the same were never really changed, whatever text the database kept
        if (is_string($a) && is_string($b)) {
            $decodedA = json_decode($a, true);
            $decodedB = json_decode($b, true);

            if (is_array($decodedA) && is_array($decodedB)) {
                return $decodedA == $decodedB;
            }
        }

        return (string) $a === (string) $b;
    }

    // Returns the rows it wrote, as ['table' => ..., 'id' => ...], for assertParentsExist()
    private function undoUpdate(Activity $row): array
    {
        $model = $this->model($row->subject_type);
        $current = $this->current($model, $row->subject_id);

        if (! $current) {
            throw new CannotUndoChange($this->name($model, $row->subject_id).' has been deleted since.');
        }

        $this->assertUnchanged($this->name($model, $row->subject_id), $current, $row->attribute_changes->get('attributes'));

        $old = $row->attribute_changes->get('old');
        $this->assertHaveParents($model->getTable(), [[...$old, 'id' => $row->subject_id]], self::FOREIGN_KEYS[$model->getTable()] ?? []);
        // Its own numbers may have moved to another account since (SMS land on it silently otherwise)
        $this->assertNumbersFree($model->getTable(), $old, $current->name ?? null, $row->subject_id);

        DB::table($model->getTable())
            ->where($model->getKeyName(), $row->subject_id)
            ->update($old);

        return [['table' => $model->getTable(), 'id' => $row->subject_id]];
    }

    private function undoDelete(Activity $row): array
    {
        $model = $this->model($row->subject_type);

        if ($this->current($model, $row->subject_id)) {
            throw new CannotUndoChange($this->name($model, $row->subject_id).' is already back.');
        }

        $old = $row->attribute_changes->get('old');
        $this->assertHaveParents($model->getTable(), [$old], self::FOREIGN_KEYS[$model->getTable()] ?? []);
        $this->assertStillUnique($model->getTable(), [$old]);
        // Its own numbers may have moved to another account since (SMS land on it silently otherwise)
        $this->assertNumbersFree($model->getTable(), $old, $old['name'] ?? null, $row->subject_id);

        // Back with its old id, so whatever pointed at it finds it again
        DB::table($model->getTable())->insert($old);

        return [['table' => $model->getTable(), 'id' => $row->subject_id]];
    }

    // Plain rows a change deleted (ChangeRecorder::rowsDeleted), back with their ids
    private function undoRowsDeleted(Activity $row): array
    {
        $table = $row->getProperty('table');
        $rows = $row->getProperty('rows');
        $ids = array_column($rows, 'id');

        if (($back = DB::table($table)->whereIn('id', $ids)->value('id')) !== null) {
            throw new CannotUndoChange($this->tableName($table).' '.$back.' is already back.');
        }

        // Checked before the insert as well as at the end: a real foreign key (budget_category's) would
        // otherwise fail the insert itself, with no reason to give
        $this->assertHaveParents($table, $rows);

        // Also before the insert: restoring a row that repeats a pair already in the table would count
        // that pair twice over, with no unique index to catch it
        $this->assertRowIsUnique($table, $rows);
        $this->assertStillUnique($table, $rows);

        DB::table($table)->insert($rows);

        return array_map(fn ($id) => ['table' => $table, 'id' => $id], $ids);
    }

    private function undoColumnChange(Activity $row): array
    {
        $model = $this->model($row->getProperty('model'));
        $column = $row->getProperty('column');
        $from = $row->getProperty('from');
        $key = $model->getKeyName();

        $current = DB::table($model->getTable())->whereIn($key, array_keys($from))->pluck($column, $key);

        foreach ($from as $id => $old) {
            if (! $current->has($id)) {
                throw new CannotUndoChange($this->name($model, $id).' has been deleted since.');
            }

            if (! self::same($current[$id], $row->getProperty('to'))) {
                throw new CannotUndoChange($this->name($model, $id).' has been changed since.');
            }
        }

        if (in_array($column, self::FOREIGN_KEYS[$model->getTable()] ?? [], true)) {
            $this->assertHaveParents($model->getTable(), array_map(fn ($id, $old) => ['id' => $id, $column => $old], array_keys($from), $from), [$column]);
        }

        $idsByValue = [];
        foreach ($from as $id => $old) {
            $idsByValue[json_encode($old)][] = $id;
        }

        foreach ($idsByValue as $old => $ids) {
            DB::table($model->getTable())->whereIn($key, $ids)->update([$column => json_decode($old, true)]);
        }

        return array_map(fn ($id) => ['table' => $model->getTable(), 'id' => $id], array_keys($from));
    }

    /**
     * Rows of one model a change wrote with a query (ChangeRecorder::rowsChanged()), each back to what it was, unless one
     * has changed since (or gone), would point at a parent that's gone, or, for a transaction going back to an ordinary
     * one, is a leg of a transfer this change didn't make (one linked since), or has a balance check on another account
     * than the one it goes back to (read since). Rows with the same old values go back in one UPDATE.
     *
     * @param  array<int, int>  $transfers  the transfers this change made, which go too
     */
    private function undoRowsChanged(Activity $row, array $transfers): array
    {
        $model = $this->model($row->getProperty('model'));
        $table = $model->getTable();
        $key = $model->getKeyName();
        $changes = collect($row->getProperty('rows'))->mapWithKeys(fn (array $change, $id) => [(int) $id => $change]);
        $current = DB::table($table)->whereIn($key, $changes->keys()->all())->get()->keyBy(fn ($found) => (int) $found->{$key});

        foreach ($changes as $id => $change) {
            $now = $current->get($id) ?? throw new CannotUndoChange($this->name($model, $id).' has been deleted since.');
            $this->assertUnchanged($this->name($model, $id), $now, $change['new']);
        }

        $old = $changes->map(fn (array $change, int $id) => [...$change['old'], 'id' => $id])->values()->all();
        $this->assertHaveParents($table, $old, self::FOREIGN_KEYS[$table] ?? []);

        if ($table === 'transactions') {
            $this->assertOffNewTransfers($model, $changes, $transfers);
            $this->assertNoChecksElsewhere($model, $changes);
        }

        $idsByOld = [];
        foreach ($changes as $id => $change) {
            $idsByOld[json_encode($change['old'])][] = $id;
        }

        foreach ($idsByOld as $values => $ids) {
            DB::table($table)->whereIn($key, $ids)->update(json_decode($values, true));
        }

        return $changes->keys()->map(fn (int $id) => ['table' => $table, 'id' => $id])->all();
    }

    /**
     * Refuses when a transaction going back to an ordinary one is a leg of a transfer other than one in $transfers
     * (which this change made, and which goes too).
     *
     * @param  Collection<int, array{old: array<string, mixed>, new: array<string, mixed>}>  $changes
     * @param  array<int, int>  $transfers
     */
    private function assertOffNewTransfers(Model $model, Collection $changes, array $transfers): void
    {
        $ids = $changes->filter(fn (array $change) => ($change['old']['kind'] ?? null) === 'standard')->keys()->all();

        if ($ids === []) {
            return;
        }

        $other = DB::table('transfers')
            ->where(fn ($query) => $query->whereIn('out_transaction_id', $ids)->orWhereIn('in_transaction_id', $ids))
            ->whereNotIn('id', $transfers)
            ->first();

        if ($other) {
            $id = in_array((int) $other->out_transaction_id, $ids, true) ? (int) $other->out_transaction_id : (int) $other->in_transaction_id;

            throw new CannotUndoChange($this->name($model, $id).' is part of a transfer made since.');
        }
    }

    /**
     * Refuses when a transaction going back to another account (or to none) has a balance check on an account other
     * than that one: read from its SMS since it moved, it would be left pointing at a transaction that isn't there.
     *
     * @param  Collection<int, array{old: array<string, mixed>, new: array<string, mixed>}>  $changes
     */
    private function assertNoChecksElsewhere(Model $model, Collection $changes): void
    {
        $moved = $changes->filter(fn (array $change) => array_key_exists('account_id', $change['old']));

        if ($moved->isEmpty()) {
            return;
        }

        $checks = DB::table('balance_checks')->whereIn('transaction_id', $moved->keys()->all())->get(['transaction_id', 'account_id']);

        foreach ($checks as $check) {
            $back = $moved[(int) $check->transaction_id]['old']['account_id'];

            if ($back === null || (int) $back !== (int) $check->account_id) {
                throw new CannotUndoChange($this->name($model, $check->transaction_id).' has a balance check read since.');
            }
        }
    }

    /**
     * The ids of the rows of $table a change created, as models (created) or plain rows (rows-created).
     *
     * @return array<int, int>
     */
    private function createdIds(Collection $rows, string $table): array
    {
        return $rows->whereIn('event', ['created', 'rows-created'])->flatMap(function (Activity $row) use ($table) {
            if ($row->event === 'rows-created') {
                return $row->getProperty('table') === $table ? array_column($row->getProperty('rows'), 'id') : [];
            }

            return $this->model($row->subject_type)->getTable() === $table ? [$row->subject_id] : [];
        })->map(fn ($id) => (int) $id)->values()->all();
    }

    // Model rows (created) and plain rows (rows-created) alike, children first
    private function removeCreated(Collection $created): void
    {
        $entries = $created->flatMap(function (Activity $row) {
            if ($row->event === 'rows-created') {
                $table = $row->getProperty('table');

                return array_map(fn (array $attributes) => [
                    'table' => $table,
                    'key' => 'id',
                    'id' => $attributes['id'],
                    'attributes' => $attributes,
                    'name' => $this->tableName($table).' '.$attributes['id'],
                ], $row->getProperty('rows'));
            }

            $model = $this->model($row->subject_type);

            return [[
                'table' => $model->getTable(),
                'key' => $model->getKeyName(),
                'id' => $row->subject_id,
                'attributes' => $row->attribute_changes->get('attributes'),
                'name' => $this->name($model, $row->subject_id),
            ]];
        });

        $order = fn (array $entry) => ($index = array_search($entry['table'], self::REMOVAL_ORDER, true)) === false
            ? count(self::REMOVAL_ORDER)
            : $index;

        foreach ($entries->sortBy($order) as $entry) {
            $current = DB::table($entry['table'])->where($entry['key'], $entry['id'])->first();

            // Already gone, which is what undo wants
            if (! $current) {
                continue;
            }

            $this->assertUnchanged($entry['name'], $current, $entry['attributes']);

            foreach (self::REFERENCES[$entry['table']] ?? [] as [$table, $column]) {
                if (DB::table($table)->where($column, $entry['id'])->exists()) {
                    throw new CannotUndoChange($entry['name'].' is used by other '.str_replace('_', ' ', $table).' now.');
                }
            }

            // The query builder, not Eloquent: a brand's or category's delete events would take more with them
            DB::table($entry['table'])->where($entry['key'], $entry['id'])->delete();
        }
    }

    /**
     * $written is every row undo wrote this time, as ['table' => ..., 'id' => ...] (possibly several
     * per table). Refuses the whole undo if any of them now points at a parent that no longer exists.
     */
    private function assertParentsExist(array $written): void
    {
        foreach (collect($written)->groupBy('table') as $table => $entries) {
            if ((self::PARENTS[$table] ?? []) === []) {
                continue;
            }

            $ids = $entries->pluck('id')->unique()->values();

            // A row something else in this same undo removed again points nowhere, so it isn't read back
            $rows = DB::table($table)->whereIn('id', $ids)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();

            $this->assertHaveParents($table, $rows);
        }
    }

    /**
     * Refuses when one of $rows (each with its id) points at a parent that doesn't exist; only through the
     * columns in $only when given.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  ?array<int, string>  $only
     */
    private function assertHaveParents(string $table, array $rows, ?array $only = null): void
    {
        $parents = self::PARENTS[$table] ?? [];

        foreach ($only === null ? $parents : array_intersect_key($parents, array_flip($only)) as $column => $parentTable) {
            $values = collect($rows)->pluck($column)->filter(fn ($value) => $value !== null)->unique()->values();

            if ($values->isEmpty()) {
                continue;
            }

            $existing = DB::table($parentTable)->whereIn('id', $values)->pluck('id')->map(fn ($id) => (string) $id)->all();

            foreach ($rows as $row) {
                $value = $row[$column] ?? null;

                if ($value !== null && ! in_array((string) $value, $existing, true)) {
                    throw new CannotUndoChange(
                        $this->tableName($parentTable).' '.$value.' has been deleted since, so '.$this->tableName($table).' '.$row['id']." can't come back."
                    );
                }
            }
        }
    }

    /**
     * Refuses to put an accounts row's numbers back when another account holds one of them now: AccountService
     * itself never lets two accounts share a number, and new SMS naming it would otherwise land silently on
     * the account that's being undone instead of the one the owner actually gave it to since.
     */
    private function assertNumbersFree(string $table, array $old, ?string $name, mixed $excludeId): void
    {
        if ($table !== 'accounts' || ! array_key_exists('numbers', $old)) {
            return;
        }

        $numbers = array_map('strval', json_decode((string) $old['numbers'], true) ?: []);

        if ($numbers === []) {
            return;
        }

        $others = DB::table('accounts')->where('id', '!=', $excludeId)->get(['name', 'numbers']);

        foreach ($others as $other) {
            foreach (array_map('strval', json_decode((string) $other->numbers, true) ?: []) as $taken) {
                if (in_array($taken, $numbers, true)) {
                    throw new CannotUndoChange("{$taken} is on {$other->name} now, so {$name} can't take it back.");
                }
            }
        }
    }

    /**
     * Refuses when restoring one of $rows would repeat a SAME_ROW pair a row already in the table has:
     * checked against the table itself, not the rows being restored together, so two of them don't refuse
     * each other over a pair the change itself only ever wrote once.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function assertRowIsUnique(string $table, array $rows): void
    {
        $columns = self::SAME_ROW[$table] ?? null;

        if ($columns === null) {
            return;
        }

        [$first, $second] = $columns;

        foreach ($rows as $row) {
            if (DB::table($table)->where($first, $row[$first])->where($second, $row[$second])->exists()) {
                throw new CannotUndoChange(
                    $this->tableName(self::PARENTS[$table][$first]).' '.$row[$first].' counts '
                    .$this->tableName(self::PARENTS[$table][$second]).' '.$row[$second].' again since.'
                );
            }
        }
    }

    /**
     * Refuses when a value one of $rows holds in a UNIQUE column is another row's now: a leg linked into another
     * transfer since can't be this transfer's again.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function assertStillUnique(string $table, array $rows): void
    {
        foreach (self::UNIQUE[$table] ?? [] as $column) {
            foreach ($rows as $row) {
                $value = $row[$column] ?? null;

                if ($value !== null && DB::table($table)->where($column, $value)->where('id', '!=', $row['id'])->exists()) {
                    $parent = self::PARENTS[$table][$column] ?? null;

                    throw new CannotUndoChange(
                        ($parent ? $this->tableName($parent).' ' : '').$value.' is on another '.Str::lower($this->tableName($table)).' now.'
                    );
                }
            }
        }
    }

    // A table's singular, headline name, matching name() for the model it belongs to: "brands" -> "Brand"
    private function tableName(string $table): string
    {
        return Str::headline(Str::singular($table));
    }

    // $name says which row it is, the way the reasons do: "Transaction 12", "Budget Category 7"
    private function assertUnchanged(string $name, object $current, array $expected): void
    {
        foreach ($expected as $column => $value) {
            if (! in_array($column, self::DERIVED, true) && ! self::same($current->{$column} ?? null, $value)) {
                throw new CannotUndoChange($name.' has been changed since.');
            }
        }
    }

    private function current(Model $model, mixed $id): ?object
    {
        return DB::table($model->getTable())->where($model->getKeyName(), $id)->first();
    }

    private function model(string $type): Model
    {
        $class = Relation::getMorphedModel($type) ?? $type;

        return new $class;
    }

    private function name(Model $model, mixed $id): string
    {
        return Str::headline(class_basename($model)).' '.$id;
    }
}
