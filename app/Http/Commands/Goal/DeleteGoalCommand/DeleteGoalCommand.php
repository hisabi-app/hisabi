<?php

namespace App\Http\Commands\Goal\DeleteGoalCommand;

readonly class DeleteGoalCommand
{
    public function __construct(
        public int $id
    ) {}
}
