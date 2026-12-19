<?php

namespace App\Domains\Metrics\Metrics;

use App\Domains\Metrics\Metric;
use App\Domains\Transaction\Models\Transaction;

class CirclePackMetric extends Metric
{
    public function calculate(): array
    {
        $colors = [
            'red' => '#ef4444',
            'blue' => '#3b82f6',
            'green' => '#22c55e',
            'orange' => '#f97316',
            'purple' => '#A754F7',
            'pink' => '#ec4899',
            'indigo' => '#6366f1',
            'gray' => '#94A4B8'
        ];

        $transactions = Transaction::query();

        if ($range = $this->getRawRange()) {
            $transactions->whereBetween('transactions.created_at', $range);
        }

        // Every brand's total under its category; brands without a category have nowhere to sit.
        // Brands with the same name in the same category share one circle.
        $brands = $this->ledger()->byBrand($transactions)
            ->with('brand.category')
            ->get()
            ->filter(fn (Transaction $row) => $row->brand?->category)
            ->groupBy(fn (Transaction $row) => $row->brand->category_id . '|' . $row->brand->name)
            ->map(fn ($rows) => (object) [
                'type' => $rows->first()->brand->category->type,
                'name' => $rows->first()->brand->category->name,
                'color' => $rows->first()->brand->category->color,
                'brand_name' => $rows->first()->brand->name,
                'value' => $rows->sum(fn (Transaction $row) => (float) $row->total),
            ])
            ->values();

        $rootLevel = ["children" => []];
        foreach ($brands->groupBy(['type', 'name']) as $key => $value) {
            $innerChildren = [];
            foreach ($value as $innerKey => $innerValue) {
                $innerChildren[] = [
                    "label" => $innerKey,
                    "children" => $innerValue->map(function ($item) use ($colors) {
                        return [
                            "label" => $item->brand_name,
                            "value" => $item->value,
                            "color" => $colors[$item->color] ?? 'white'
                        ];
                    })->toArray()
                ];
            }
            $rootLevel["children"][] = [
                "label" => $key,
                "children" => $innerChildren
            ];
        }

        return $rootLevel;
    }
}
