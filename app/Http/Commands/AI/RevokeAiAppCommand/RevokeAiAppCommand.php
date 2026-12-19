<?php

namespace App\Http\Commands\AI\RevokeAiAppCommand;

readonly class RevokeAiAppCommand
{
    public function __construct(
        public string $clientId,
        public int $userId
    ) {}
}
