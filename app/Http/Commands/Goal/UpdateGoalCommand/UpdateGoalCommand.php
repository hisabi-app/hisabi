<?php

namespace App\Http\Commands\Goal\UpdateGoalCommand;

readonly class UpdateGoalCommand
{
    public function __construct(
        public int $id,
        public array $data
    ) {}
}
