<?php

namespace App\Http\Commands\AI\RevokeAiAppCommand;

use Illuminate\Http\JsonResponse;
use Laravel\Passport\Client;

readonly class RevokeAiAppCommandResponse
{
    public function __construct(
        private ?Client $client
    ) {}

    public static function notFound(): self
    {
        return new self(null);
    }

    public function toResponse(): JsonResponse
    {
        if (! $this->client) {
            return response()->json(['message' => 'That app isn’t connected.'], 404);
        }

        return response()->json([
            'app' => ['id' => $this->client->getKey(), 'name' => $this->client->name],
        ]);
    }
}
