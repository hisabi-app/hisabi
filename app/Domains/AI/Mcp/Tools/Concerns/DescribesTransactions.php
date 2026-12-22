<?php

namespace App\Domains\AI\Mcp\Tools\Concerns;

use App\Domains\AI\Mcp\Tools\AskTool;
use App\Domains\AI\Services\LookupService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Transaction\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

/**
 * How the transaction tools read days and write transactions back: one row shape for every answer,
 * amounts the way the app writes them ("1,234.50"), and days as YYYY-MM-DD, never in the future.
 */
trait DescribesTransactions
{
    /**
     * A transaction as the tools answer with it. Load brand.category and account first, for a list.
     *
     * @return array{id: int, date: string, amount: float, brand: string, category: ?string, type: ?string, account: ?string, direction: string, note: ?string}
     */
    protected function row(Transaction $transaction): array
    {
        $category = $transaction->brand?->category;

        return [
            'id' => $transaction->id,
            'date' => $transaction->created_at->format('Y-m-d'),
            'amount' => (float) $transaction->amount,
            'brand' => $transaction->brand?->name ?? AskTool::NO_BRAND,
            'category' => $category?->name,
            // A brand without a category gives its transactions no kind of money
            'type' => $category ? (array_search($category->type, LookupService::TYPES, true) ?: null) : null,
            // The account's name (never its numbers), null on none; read only when it has one
            'account' => $transaction->account_id === null ? null : $transaction->account?->name,
            // Which way the money moved on the account: out or in
            'direction' => $transaction->direction,
            'note' => $transaction->note,
        ];
    }

    // "45.00 at Corner Shop on 2026-12-03": what a delete would take, for the person to agree to
    protected function describe(Transaction $transaction): string
    {
        return $this->money($transaction->amount) . ' ' . $this->at($transaction->brand) . ' on ' . $transaction->created_at->format('Y-m-d');
    }

    // "at Corner Shop", or "with no brand" for one whose brand was deleted
    protected function at(?Brand $brand): string
    {
        return $brand ? "at {$brand->name}" : 'with no brand';
    }

    // An amount the way the app writes it: 1234.5 is "1,234.50"
    protected function money(float|string $amount): string
    {
        return number_format((float) $amount, 2);
    }

    // A day in a summary: "3 Dec", with the year when it isn't this one
    protected function shortDay(CarbonInterface $date): string
    {
        return $date->format($date->year === now()->year ? 'j M' : 'j M Y');
    }

    /**
     * The latest day it is anywhere right now. Hisabi's clock runs on UTC, but the owner's days are local
     * (the dates banks write), so a day only counts as the future once it hasn't started anywhere yet:
     * otherwise, just after midnight east of UTC, today would be refused.
     */
    protected function lastDay(): string
    {
        return now()->setTimezone('+14:00')->format('Y-m-d');
    }

    /**
     * The day given as $key, YYYY-MM-DD and not in the future, or null when it isn't given.
     */
    protected function day(Request $request, string $key = 'date'): ?string
    {
        $request->validate([$key => ['nullable', 'string', 'date_format:Y-m-d']], [
            'string' => 'Dates must be YYYY-MM-DD, like 2026-01-31.',
            'date_format' => 'Dates must be YYYY-MM-DD, like 2026-01-31.',
        ]);

        $day = $request->get($key);

        if (blank($day)) {
            return null;
        }

        $this->refuseFuture($day, $key);

        return $day;
    }

    /**
     * Refuses $day (YYYY-MM-DD) under $key once it hasn't started anywhere yet. $which says which one it is,
     * when a call gives many ("Line 3: ").
     */
    protected function refuseFuture(string $day, string $key, string $which = ''): void
    {
        if ($day > $this->lastDay()) {
            throw ValidationException::withMessages([$key => "{$which}{$day} is in the future. Hisabi records money that has already moved."]);
        }
    }
}
