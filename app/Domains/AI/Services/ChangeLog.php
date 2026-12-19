<?php

namespace App\Domains\AI\Services;

use App\Domains\AI\Exceptions\CannotUndoChange;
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
 * activity per row it wrote, tied together by a group id in their properties.
 */
class ChangeLog
{
    public const LOG = 'mcp';

    // What points at each table: undo never leaves a row pointing at nothing
    private const REFERENCES = [
        'transactions' => [['sms', 'transaction_id']],
        'brands' => [['transactions', 'brand_id']],
        'categories' => [['brands', 'category_id'], ['budget_category', 'category_id']],
        'budgets' => [['budget_category', 'budget_id']],
    ];

    // Rows a change created are removed children first, so their parents are free to go
    private const REMOVAL_ORDER = ['sms', 'budget_category', 'transactions', 'budgets', 'brands', 'categories'];

    /**
     * Runs one change in a transaction and records it as $summary, made by $app.
     * $write gets a ChangeRecorder to record each row it creates, updates or deletes.
     */
    public function run(string $summary, string $app, Closure $write): mixed
    {
        return DB::transaction(function () use ($summary, $app, $write) {
            $group = (string) Str::uuid();
            $recorder = new ChangeRecorder($group);
            $result = $write($recorder);

            if ($recorder->hasChanges()) {
                activity(self::LOG)
                    ->event('change')
                    ->withProperties(['group' => $group, 'app' => $app])
                    ->log($summary);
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

            // Updates, deletes and column changes go back in reverse order, then created rows are removed
            foreach ($rows->where('event', '!=', 'created') as $row) {
                match ($row->event) {
                    'updated' => $this->undoUpdate($row),
                    'deleted' => $this->undoDelete($row),
                    'column-changed' => $this->undoColumnChange($row),
                };
            }

            $this->removeCreated($rows->where('event', 'created'));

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

        return (string) $a === (string) $b;
    }

    private function undoUpdate(Activity $row): void
    {
        $model = $this->model($row->subject_type);
        $current = $this->current($model, $row->subject_id);

        if (! $current) {
            throw new CannotUndoChange($this->name($model, $row->subject_id).' has been deleted since.');
        }

        $this->assertUnchanged($model, $row->subject_id, $current, $row->attribute_changes->get('attributes'));

        DB::table($model->getTable())
            ->where($model->getKeyName(), $row->subject_id)
            ->update($row->attribute_changes->get('old'));
    }

    private function undoDelete(Activity $row): void
    {
        $model = $this->model($row->subject_type);

        if ($this->current($model, $row->subject_id)) {
            throw new CannotUndoChange($this->name($model, $row->subject_id).' is already back.');
        }

        // Back with its old id, so whatever pointed at it finds it again
        DB::table($model->getTable())->insert($row->attribute_changes->get('old'));
    }

    private function undoColumnChange(Activity $row): void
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

        $idsByValue = [];
        foreach ($from as $id => $old) {
            $idsByValue[json_encode($old)][] = $id;
        }

        foreach ($idsByValue as $old => $ids) {
            DB::table($model->getTable())->whereIn($key, $ids)->update([$column => json_decode($old, true)]);
        }
    }

    private function removeCreated(Collection $created): void
    {
        $order = fn (Activity $row) => ($index = array_search($this->model($row->subject_type)->getTable(), self::REMOVAL_ORDER, true)) === false
            ? count(self::REMOVAL_ORDER)
            : $index;

        foreach ($created->sortBy($order) as $row) {
            $model = $this->model($row->subject_type);
            $current = $this->current($model, $row->subject_id);

            // Already gone, which is what undo wants
            if (! $current) {
                continue;
            }

            $this->assertUnchanged($model, $row->subject_id, $current, $row->attribute_changes->get('attributes'));

            foreach (self::REFERENCES[$model->getTable()] ?? [] as [$table, $column]) {
                if (DB::table($table)->where($column, $row->subject_id)->exists()) {
                    throw new CannotUndoChange($this->name($model, $row->subject_id).' is used by other '.str_replace('_', ' ', $table).' now.');
                }
            }

            // The query builder, not Eloquent: a brand's or category's delete events would take more with them
            DB::table($model->getTable())->where($model->getKeyName(), $row->subject_id)->delete();
        }
    }

    private function assertUnchanged(Model $model, mixed $id, object $current, array $expected): void
    {
        foreach ($expected as $column => $value) {
            if (! self::same($current->{$column} ?? null, $value)) {
                throw new CannotUndoChange($this->name($model, $id).' has been changed since.');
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
