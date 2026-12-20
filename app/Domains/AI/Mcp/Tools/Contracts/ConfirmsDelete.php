<?php

namespace App\Domains\AI\Mcp\Tools\Contracts;

use App\Domains\AI\Services\ChangeRecorder;

/**
 * A delete_* tool: it holds a delete in PendingDeletes under its kind, and carries it out once confirm_delete
 * is called with the confirmation id. ConfirmDelete::KINDS maps each kind to the tool that confirms it.
 */
interface ConfirmsDelete
{
    /**
     * Deletes row $id, if it's still what $what says (what the person agreed to), recording on $change every
     * row that goes. Refuses with a ValidationException under confirmation_id when it's gone or has changed.
     * Runs inside ChangeLog::run(), so a refusal leaves nothing behind.
     *
     * @return array{deleted: string, summary: string}
     */
    public function confirm(int $id, string $what, ChangeRecorder $change): array;
}
