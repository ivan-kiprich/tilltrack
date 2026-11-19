<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Sale;
use App\Models\SaleItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Sale confirmation: never exposes unit/line/total cost; profit is Owner-only.
 *
 * @mixin Sale
 */
final class SaleConfirmationResource extends JsonResource
{
    /**
     * @return array{id: int, number: string, status: string, status_label: string, sold_at: string, item_count: int, total_amount: string, lines: list<array{id: int, product_name: string, quantity: int, unit_price: string, line_total: string}>, profit?: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => (string) $this->number,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'sold_at' => $this->sold_at->toIso8601String(),
            'item_count' => (int) $this->items->sum('quantity'),
            'total_amount' => $this->total_amount,
            'lines' => array_values($this->items->map(fn (SaleItem $item): array => [
                'id' => $item->id,
                'product_name' => $item->product_name,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'line_total' => $item->line_total,
            ])->all()),
            'profit' => $this->when($request->user()?->isOwner() ?? false, fn (): string => $this->profit),
        ];
    }
}
