<?php

namespace App\Http\Commands\AI\UndoAiChangeCommand;

readonly class UndoAiChangeCommand
{
    public function __construct(
        public string $group
    ) {}
}
