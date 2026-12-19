<?php

namespace App\Http\Commands\AI\RevokeAiAppCommand;

use App\Domains\AI\Services\AiAppService;
use Illuminate\Support\Facades\DB;

class RevokeAiAppCommandHandler
{
    public function __construct(
        private readonly AiAppService $aiAppService
    ) {}

    public function handle(RevokeAiAppCommand $command): RevokeAiAppCommandResponse
    {
        return DB::transaction(function () use ($command) {
            $client = $this->aiAppService->revoke($command->clientId, $command->userId);

            return $client
                ? new RevokeAiAppCommandResponse($client)
                : RevokeAiAppCommandResponse::notFound();
        });
    }
}
