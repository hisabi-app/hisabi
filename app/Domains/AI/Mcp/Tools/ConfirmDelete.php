<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Mcp\Tools\Contracts\ConfirmsDelete;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\AI\Services\PendingDeletes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use LogicException;

#[Name('confirm_delete')]
#[Title('Confirm a delete or merge')]
#[Description(
    'Deletes what a delete_* tool described, or merges the brands merge_brands described, by the confirmation id it gave. Call it '
    . 'only once the person has agreed to that delete or merge. An id works once, within ' . PendingDeletes::MINUTES . ' minutes, and '
    . 'only for the app that asked for it. The delete or merge is logged and can be undone with undo_change.'
)]
#[IsDestructive]
class ConfirmDelete extends WriteTool
{
    /**
     * Each kind of pending delete, and the delete_* tool that carries it out.
     *
     * @var array<string, class-string<ConfirmsDelete>>
     */
    private const KINDS = [
        DeleteTransaction::KIND => DeleteTransaction::class,
        DeleteBudget::KIND => DeleteBudget::class,
        DeleteBrand::KIND => DeleteBrand::class,
        MergeBrands::KIND => MergeBrands::class,
        DeleteCategory::KIND => DeleteCategory::class,
        DeleteAccount::KIND => DeleteAccount::class,
        DeleteTransfer::KIND => DeleteTransfer::class,
    ];

    public function __construct(ChangeLog $changes, private readonly PendingDeletes $deletes)
    {
        parent::__construct($changes);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'confirmation_id' => $schema->string()->description('The confirmation id a delete_* tool or merge_brands answered with.')->required(),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $request->validate(['confirmation_id' => ['required', 'string']], [
            'required' => 'Give the confirmation id a delete_* tool answered with.',
            'string' => 'Give the confirmation id a delete_* tool answered with.',
        ]);

        $pending = $this->deletes->take($request->string('confirmation_id')->trim()->value(), $request->user()->getAuthIdentifier(), $this->clientId($request))
            ?? throw ValidationException::withMessages(['confirmation_id' => 'That confirmation id is unknown, has expired (ids last '
                . PendingDeletes::MINUTES . ' minutes), or was used already. Nothing was deleted; call the delete_* tool again for a new one.']);

        $tool = app(self::KINDS[$pending['kind']] ?? throw new LogicException("Unknown kind of delete: {$pending['kind']}"));

        $result = $this->changes->run(fn (array $result) => $result['summary'], $this->app($request), fn (ChangeRecorder $change) => [
            // A tool that held more than one row's id (merge_brands) takes the rest as a fourth argument
            ...$tool->confirm($pending['id'], $pending['what'], $change, $pending['with']),
            'group' => $change->group(),
        ]);

        return $this->answer([
            'deleted' => $result['deleted'],
            'change' => $this->change($result['group'], $result['summary']),
        ]);
    }
}
