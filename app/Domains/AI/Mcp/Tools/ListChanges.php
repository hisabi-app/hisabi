<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\LookupService;
use App\Http\Resources\AiChangeResource;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Spatie\Activitylog\Models\Activity;

#[Name('list_changes')]
#[Title('Changes made by AI apps')]
#[Description(
    'The latest changes AI apps made in Hisabi, newest first, as Settings lists them: each with its group id (for undo_change), '
    . 'a summary, the app that made it, when, and when it was undone (null while it stands).'
)]
#[IsReadOnly]
class ListChanges extends AskTool
{
    private const MAX_ROWS = 50;

    public function __construct(LookupService $lookup, private readonly ChangeLog $changes)
    {
        parent::__construct($lookup);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->min(1)->max(self::MAX_ROWS)->description('How many to list, 10 by default.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $changes = $this->changes->latest($this->limit($request, 10, self::MAX_ROWS));

        return Response::structured([
            'changes' => $changes->map(fn (Activity $change) => AiChangeResource::make($change)->resolve())->all(),
        ]);
    }
}
