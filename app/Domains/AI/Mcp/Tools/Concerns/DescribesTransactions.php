<?php

namespace App\Domains\AI\Mcp\Tools\Concerns;

use App\Domains\AI\Mcp\Tools\AskTool;
use App\Domains\AI\Services\LookupService;
use App\Domains\Brand\Models\Brand;
use App\Domains\Currency\Services\ExchangeRates;
use App\Domains\Transaction\Models\Transaction;
use App\Http\Resources\TransferSummary;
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
     * A transaction as the tools answer with it. Load brand.category and account first, for a list, and what a leg's
     * transfer is drawn from (Transaction::loadTransfers()). A transfer leg reads "Transfer" for its brand and comes
     * with its transfer. One on an account in another currency says so: its amount is in that currency
     * (account_currency), with amount_main, the same in the main currency (null while that currency has no rate).
     *
     * @return array{id: int, date: string, amount: float, brand: string, category: ?string, type: ?string, account: ?string, direction: string, note: ?string, transfer?: array<string, mixed>}
     */
    protected function row(Transaction $transaction): array
    {
        if ($transaction->isLeg()) {
            return [
                'id' => $transaction->id,
                'date' => $transaction->created_at->format('Y-m-d'),
                'amount' => (float) $transaction->amount,
                // A leg has no brand: no category, no kind of money, never spending or income
                'brand' => TransferSummary::TRANSFER,
                'category' => null,
                'type' => null,
                'account' => $transaction->account_id === null ? null : $transaction->account?->name,
                'direction' => $transaction->direction,
                'note' => $transaction->note,
                'transfer' => $this->transferOf($transaction),
                ...$this->otherCurrency($transaction),
            ];
        }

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
            ...$this->otherCurrency($transaction),
        ];
    }

    /**
     * For a transaction on an account in another currency than the main one: that currency, and its amount in the
     * main one. Nothing otherwise, so a row in the main currency reads as it always has.
     *
     * @return array{account_currency?: string, amount_main?: ?float}
     */
    private function otherCurrency(Transaction $transaction): array
    {
        $currency = $transaction->account_id === null ? null : $transaction->account?->currency;

        if ($currency === null || strtoupper($currency) === ExchangeRates::main()) {
            return [];
        }

        return ['account_currency' => $currency, 'amount_main' => $transaction->base_amount];
    }

    /**
     * The transfer a leg is on, by its accounts' names (never their numbers): Card payment into a card, Loan payment
     * into a loan, else Transfer; the other leg's id; waiting while its other side isn't known yet, untracked when
     * that side is an account the owner doesn't track.
     *
     * @return array{id: ?int, label: string, from: ?string, to: ?string, other_leg_id: ?int, waiting: bool, untracked: bool}
     */
    protected function transferOf(Transaction $leg): array
    {
        $summary = TransferSummary::of($leg);

        return [
            'id' => $summary['id'],
            'label' => $summary['label'],
            'from' => $summary['from']['name'] ?? null,
            'to' => $summary['to']['name'] ?? null,
            'other_leg_id' => $leg->direction === Transaction::OUT ? $summary['in_transaction_id'] : $summary['out_transaction_id'],
            'waiting' => $summary['waiting'],
            'untracked' => $summary['untracked'],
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
