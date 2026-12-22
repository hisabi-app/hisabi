<?php

namespace App\Http\Queries\Transaction\ExportTransactionsQuery;

use App\Domains\Transaction\Models\Transaction;
use App\Domains\Category\Models\Category;
use Illuminate\Support\LazyCollection;
use Symfony\Component\HttpFoundation\StreamedResponse;

readonly class ExportTransactionsQueryResponse
{
    // The names the app gives each type
    private const TYPES = [
        Category::EXPENSES => 'Spending',
        Category::INCOME => 'Income',
        Category::SAVINGS => 'Savings',
        Category::INVESTMENT => 'Investment',
    ];

    public function __construct(
        private LazyCollection $transactions,
        private string $currency
    ) {}

    public function toResponse(): StreamedResponse
    {
        return response()->streamDownload(function () {
            $output = fopen('php://output', 'w');

            // A byte order mark, so Excel reads Arabic and other non-Latin names as UTF-8
            fwrite($output, "\u{FEFF}");
            // New columns go last, so the ones before keep their places in a spreadsheet built on an older export
            // The amount column is in the main currency, as totals add up; the last two say it in the account's own
            fputcsv($output, ['Date', "Amount ({$this->currency})", 'Brand', 'Category', 'Type', 'Note', 'Account', 'Direction', 'Transfer', 'Currency', 'Amount in currency'], escape: '');

            foreach ($this->transactions as $transaction) {
                fputcsv($output, $this->row($transaction), escape: '');
            }

            fclose($output);
        }, 'hisabi-transactions-' . now()->format('Y-m-d') . '.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function row(Transaction $transaction): array
    {
        $category = $transaction->brand?->category;

        return [
            $transaction->created_at?->format('Y-m-d'),
            // Empty while its account's currency has no rate at all
            $transaction->base_amount === null ? '' : $this->amount((float) $transaction->base_amount),
            $this->text($transaction->brand?->name),
            $this->text($category?->name),
            self::TYPES[$category?->type] ?? '',
            $this->text($transaction->note),
            $this->text($transaction->account?->name),
            // out or in: which way the money moved on its account
            $transaction->direction,
            $this->transfer($transaction),
            $transaction->account?->currency ?? $this->currency,
            $this->amount((float) $transaction->amount),
        ];
    }

    // A leg's other side: "to Travel card", "from Everyday", "to an account you don't track"; empty for the rest
    private function transfer(Transaction $transaction): string
    {
        if (! $transaction->isLeg()) {
            return '';
        }

        $transfer = $transaction->linkedTransfer();
        $isOut = $transaction->direction === Transaction::OUT;
        $way = $isOut ? 'to' : 'from';

        if ($transfer === null) {
            return "{$way} an account not chosen yet";
        }

        $other = $isOut ? $transfer->inTransaction : $transfer->outTransaction;

        if ($other === null) {
            return "{$way} an account you don't track";
        }

        return $this->text($other->account ? "{$way} {$other->account->name}" : "{$way} no account");
    }

    // Two decimals, or three when there is a third (KWD, BHD): 12.5 is 12.50, 12.345 stays 12.345
    private function amount(float $amount): string
    {
        $formatted = number_format($amount, 3, '.', '');

        return str_ends_with($formatted, '0') ? substr($formatted, 0, -1) : $formatted;
    }

    // A spreadsheet runs a cell starting with = + - or @ as a formula; a leading quote keeps it text
    private function text(?string $value): string
    {
        $value ??= '';

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }
}
