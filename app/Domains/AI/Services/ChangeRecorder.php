<?php

namespace App\Domains\AI\Services;

use Illuminate\Database\Eloquent\Model;

/**
 * Records, row by row, what one change made through an AI app wrote, so ChangeLog can undo it.
 * Writes that skip model events, like a query-builder UPDATE, are recorded from what the service returns.
 */
class ChangeRecorder
{
    private int $count = 0;

    public function __construct(
        private readonly string $group
    ) {}

    // Call it with the row as it ended up, after everything this change wrote to it
    public function created(Model $model): void
    {
        $this->log($model, 'created', ['attributes' => $model->getAttributes()]);
    }

    // $before is the row's getAttributes() from before the write
    public function updated(Model $model, array $before): void
    {
        $after = $model->getAttributes();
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
            'old' => array_intersect_key($before, array_flip($changed)),
            'attributes' => array_intersect_key($after, array_flip($changed)),
        ]);
    }

    public function deleted(Model $model): void
    {
        $this->log($model, 'deleted', ['old' => $model->getAttributes()]);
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

    public function hasChanges(): bool
    {
        return $this->count > 0;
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
