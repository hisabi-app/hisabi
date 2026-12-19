<?php

namespace App\Http\Commands\AI\UndoAiChangeCommand;

use App\Domains\AI\Exceptions\CannotUndoChange;
use App\Domains\AI\Services\ChangeLog;

class UndoAiChangeCommandHandler
{
    public function __construct(
        private readonly ChangeLog $changeLog
    ) {}

    // No DB::transaction here: ChangeLog::undo() runs in its own, and locks the change while it undoes it
    public function handle(UndoAiChangeCommand $command): UndoAiChangeCommandResponse
    {
        if (! $this->changeLog->find($command->group)) {
            return UndoAiChangeCommandResponse::failed('That change isn’t in the log.', 404);
        }

        try {
            return new UndoAiChangeCommandResponse($this->changeLog->undo($command->group));
        } catch (CannotUndoChange $e) {
            // Why, in words the owner reads as they are: "Transaction 12 has been changed since."
            return UndoAiChangeCommandResponse::failed($e->getMessage(), 422);
        }
    }
}
