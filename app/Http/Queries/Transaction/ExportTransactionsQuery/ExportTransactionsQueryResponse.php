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
            fputcsv($output, ['Date', "Amount ({$this->currency})", 'Brand', 'Category', 'Type', 'Note'], escape: '');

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
            number_format((float) $transaction->amount, 2, '.', ''),
            $this->text($transaction->brand?->name),
            $this->text($category?->name),
            self::TYPES[$category?->type] ?? '',
            $this->text($transaction->note),
        ];
    }

    // A spreadsheet runs a cell starting with = + - or @ as a formula; a leading quote keeps it text
    private function text(?string $value): string
    {
        $value ??= '';

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }
}
