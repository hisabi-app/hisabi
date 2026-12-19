<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Exceptions\CannotUndoChange;
use App\Http\Resources\AiChangeResource;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('undo_change')]
#[Title('Undo a change')]
#[Description(
    'Puts back what one change by an AI app did, by its group id (from list_changes, or the change a write answered with): '
    . 'what it added is removed, what it changed or deleted comes back. It refuses, saying why, when a row the change wrote '
    . 'has been changed since, so it never overwrites a later edit.'
)]
// It reverses writes, deleting what a change added
#[IsDestructive]
class UndoChange extends WriteTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'group' => $schema->string()->description('The change\'s group id, from list_changes.')->required(),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate(['group' => ['required', 'string']], [
            'required' => 'Give the change\'s group id, from list_changes.',
            'string' => 'Give the change\'s group id, from list_changes.',
        ]);

        $group = $request->string('group')->trim()->value();

        if (! Str::isUuid($group) || ! $this->changes->find($group)) {
            throw ValidationException::withMessages(['group' => 'No change has that group id. list_changes gives the ids.']);
        }

        try {
            $undone = $this->changes->undo($group);
        } catch (CannotUndoChange $e) {
            // Why, in words to pass on as they are: "Transaction 12 has been changed since."
            throw ValidationException::withMessages(['group' => "That change can't be undone: {$e->getMessage()}"]);
        }

        return Response::structured(['undone' => AiChangeResource::make($undone)->resolve()]);
    }
}
