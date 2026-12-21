<?php

namespace App\Http\Commands\Goal\CreateGoalCommand;

readonly class CreateGoalCommand
{
    public function __construct(
        public array $data
    ) {}
}
