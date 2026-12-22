<?php

namespace App\Domains\AI\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Records, row by row, what one change made through an AI app wrote, so ChangeLog can undo it.
 * Writes that skip model events, like a query-builder UPDATE, are recorded from what the service returns,
 * and rows of tables no model stands for (budget_category) as plain rows.
 */
class ChangeRecorder
{
    // How many rows one activity holds at most, for the changes that write many (rowsChanged())
    private const ROWS_PER_ACTIVITY = 500;

    private int $count = 0;

    public function __construct(
        private readonly string $group
    ) {}

    // Call it with the row as it ended up, after everything this change wrote to it
    public function created(Model $model): void
    {
        $this->log($model, 'created', ['attributes' => $this->stored($model)]);
    }

    // $before is the row's getAttributes() from before the write
    public function updated(Model $model, array $before): void
    {
        $after = $this->stored($model);
        $changed = array_keys(array_filter(
            $after,
            fn ($value, $key) => ! ChangeLog::same($before[$key] ?? null, $value),
            ARRAY_FILTER_USE_BOTH
        ));

        // A save that only touched updated_at changed nothing worth undoing
        if (array_diff($changed, [$model->getUpdatedAtColumn()]) === []) {
            return;
        }

        $this->log($model, 'updated', [
            // Every changed column, even one $before didn't hold (a row made without it took the column's
            // default, null): left out, undo would report success and leave that column changed
            'old' => array_combine($changed, array_map(fn ($key) => $before[$key] ?? null, $changed)),
            'attributes' => array_intersect_key($after, array_flip($changed)),
        ]);
    }

    public function deleted(Model $model): void
    {
        $this->log($model, 'deleted', ['old' => $model->getAttributes()]);
    }

    /**
     * Plain table rows a change inserted, such as budget_category rows, which no model stands for.
     * Each row whole, as the database stored it, its id included; undo deletes them if unchanged.
     *
     * @param  array<int, array<string, mixed>|object>  $rows
     */
    public function rowsCreated(string $table, array $rows): void
    {
        $this->logRows('rows-created', $table, $rows);
    }

    /**
     * Plain table rows a change deleted, each whole with its id, read before the delete (a foreign key's
     * cascade would take them without a trace). Undo inserts them again with their ids, once the change's
     * models are back, so the parents they point at are there first.
     *
     * @param  array<int, array<string, mixed>|object>  $rows
     */
    public function rowsDeleted(string $table, array $rows): void
    {
        $this->logRows('rows-deleted', $table, $rows);
    }

    /**
     * One column set on many rows at once, such as moving transactions to another brand.
     *
     * @param  class-string<Model>  $model
     * @param  array<int, mixed>  $from  each row's id => the value it had before
     */
    public function columnChanged(string $model, string $column, array $from, mixed $to): void
    {
        if ($from === []) {
            return;
        }

        $this->count++;

        activity(ChangeLog::LOG)
            ->event('column-changed')
            ->withProperties(['group' => $this->group, 'model' => $model, 'column' => $column, 'from' => $from, 'to' => $to])
            ->log('column-changed');
    }

    /**
     * Rows of one model written with a query, each with its own values: what it held before ('old') and what the write
     * left ('new'), only the columns that changed. Undo writes each row's old values back, unless one of the new ones
     * has changed since. Logged 500 rows to an activity.
     *
     * @param  class-string<Model>  $model
     * @param  array<int, array{old: array<string, mixed>, new: array<string, mixed>}>  $rows  id => its change
     */
    public function rowsChanged(string $model, array $rows): void
    {
        foreach (array_chunk($rows, self::ROWS_PER_ACTIVITY, true) as $chunk) {
            $this->count++;

            activity(ChangeLog::LOG)
                ->event('rows-changed')
                ->withProperties(['group' => $this->group, 'model' => $model, 'rows' => $chunk])
                ->log('rows-changed');
        }
    }

    public function hasChanges(): bool
    {
        return $this->count > 0;
    }

    // The change's id, which list_changes and undo_change know it by, once it has written something
    public function group(): ?string
    {
        return $this->hasChanges() ? $this->group : null;
    }

    // What the database actually stored, not what PHP sent: MySQL re-encodes JSON and rounds a
    // decimal beyond its column's scale, so logging PHP's own values can make undo see a change
    // that never happened
    private function stored(Model $model): array
    {
        return (array) DB::table($model->getTable())->where($model->getKeyName(), $model->getKey())->first();
    }

    private function logRows(string $event, string $table, array $rows): void
    {
        $rows = array_values(array_map(fn ($row) => (array) $row, $rows));

        if ($rows === []) {
            return;
        }

        foreach ($rows as $row) {
            if (! isset($row['id'])) {
                throw new InvalidArgumentException("A {$table} row is recorded with its id, so undo can find it again.");
            }
        }

        $this->count++;

        activity(ChangeLog::LOG)
            ->event($event)
            ->withProperties(['group' => $this->group, 'table' => $table, 'rows' => $rows])
            ->log($event);
    }

    private function log(Model $model, string $event, array $changes): void
    {
        $this->count++;

        activity(ChangeLog::LOG)
            ->performedOn($model)
            ->event($event)
            ->withChanges($changes)
            ->withProperty('group', $this->group)
            ->log($event);
    }
}
