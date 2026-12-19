<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Mcp\Tools\Contracts\ConfirmsDelete;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\AI\Services\ChangeRecorder;
use App\Domains\AI\Services\PendingDeletes;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandService;
use App\Domains\Category\Services\CategoryService;
use App\Domains\Transaction\Models\Transaction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('delete_brand')]
#[Title('Delete a brand: first step')]
#[Description(
    'The first of two steps to delete a brand, given by its id (from list_brands) or name. It deletes nothing: it answers with what '
    . 'would go and a confirmation id. Ask the person; only if they agree, call confirm_delete with that id. Its transactions stay, with '
    . 'no brand: they show in Needs you as "No brand" and count in no total until they get one. To fold a duplicate into another brand, '
    . 'use merge_brands instead, which keeps its transactions counted. A category\'s "Others" brand is never deleted. The id works once, '
    . 'within ' . PendingDeletes::MINUTES . ' minutes.'
)]
// Nothing changes until confirm_delete, which is the step an app should ask about
#[IsReadOnly]
class DeleteBrand extends TidyTool implements ConfirmsDelete
{
    public const KIND = 'brand';

    public function __construct(ChangeLog $changes, BrandService $brands, CategoryService $categories, private readonly PendingDeletes $deletes)
    {
        parent::__construct($changes, $brands, $categories);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The brand\'s id, from list_brands. Or give brand instead.'),
            'brand' => $schema->string()->description('The brand\'s name, when no id is given.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $brand = $this->brandFrom($request)->loadCount('transactions');
        $this->refuseOthers($brand, 'deleted', $request->filled('id') ? 'id' : 'brand');

        $what = $this->describeBrand($brand);
        $pending = $this->deletes->hold(self::KIND, $brand->id, $what, $request->user()->getAuthIdentifier(), $this->clientId($request));
        $count = (int) $brand->transactions_count;

        return $this->answer([
            'would_delete' => $what,
            'brand' => $this->brandRow($brand),
            'leaves' => $count === 0
                ? 'It has no transactions.'
                : ($count === 1 ? 'Its transaction stays' : "Its {$count} transactions stay") . ', with no brand: Needs you lists them as "No brand", '
                    . 'and they count in no total until they get one.',
            'confirmation_id' => $pending['id'],
            'expires_at' => $pending['expires_at']->toIso8601String(),
            'next' => 'Nothing is deleted yet. Ask the person whether to delete ' . $what . '; only if they agree, call confirm_delete '
                . 'with this confirmation_id. It works once, within ' . PendingDeletes::MINUTES . ' minutes.',
        ]);
    }

    /**
     * Deletes the brand, if it's still what the person agreed to delete. Its row is read whole first; BrandService::delete()
     * leaves its transactions with no brand, which undo points back at it once it's back with its id.
     */
    public function confirm(int $id, string $what, ChangeRecorder $change): array
    {
        $brand = Brand::query()->with('category')->withCount('transactions')->find($id)
            ?? throw ValidationException::withMessages(['confirmation_id' => 'That brand has been deleted already.']);

        if (($now = $this->describeBrand($brand)) !== $what) {
            throw ValidationException::withMessages(['confirmation_id' => "That brand has changed since: it's now {$now}. "
                . 'Nothing was deleted; call delete_brand again, so the person agrees to what would go now.']);
        }

        $this->refuseOthers($brand, 'deleted', 'confirmation_id');

        $row = Brand::query()->findOrFail($id);
        $stamps = $this->stamps(Transaction::class, 'brand_id', [$id]);
        $deleted = $this->brands->delete($id);

        $change->columnChanged(Transaction::class, 'brand_id', array_fill_keys($deleted['transaction_ids'], $id), null);
        $this->recordStamps($change, Transaction::class, array_intersect_key($stamps, array_flip($deleted['transaction_ids'])));
        // Last, so undo brings the brand back before it points its transactions at it again
        $change->deleted($row);

        $count = count($deleted['transaction_ids']);

        return [
            'deleted' => $what,
            'summary' => "Deleted the brand {$brand->name}" . match ($count) {
                0 => '',
                1 => ' (1 transaction now has no brand)',
                default => " ({$count} transactions now have no brand)",
            },
        ];
    }

    // "the brand Corner Shop in Groceries, with 12 transactions": what the person agrees to delete
    private function describeBrand(Brand $brand): string
    {
        return "the brand {$brand->name}" . ($brand->category ? " in {$brand->category->name}" : ' (no category)')
            . ', with ' . self::counted((int) $brand->transactions_count, 'transaction');
    }
}
