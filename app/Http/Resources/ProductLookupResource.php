<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Seller-facing product row: never exposes purchase price or any cost/profit data.
 *
 * @mixin Product
 */
final class ProductLookupResource extends JsonResource
{
    private ?int $globalLowStockThreshold = null;

    /**
     * Set the shop-wide threshold (null when settings are unavailable), resolved once per request.
     */
    public function withGlobalLowStockThreshold(?int $threshold): self
    {
        $this->globalLowStockThreshold = $threshold;

        return $this;
    }

    /**
     * @return array{id: int, name: string, category: string, selling_price: string, quantity: int, stock_status: 'ok'|'low'|'out'}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'category' => $this->category->name ?? '',
            'selling_price' => $this->selling_price,
            'quantity' => $this->quantity,
            'stock_status' => $this->stockStatus(),
        ];
    }

    /**
     * @return 'ok'|'low'|'out'
     */
    private function stockStatus(): string
    {
        if ($this->isOutOfStock()) {
            return 'out';
        }

        $threshold = $this->low_stock_threshold ?? $this->globalLowStockThreshold;

        return $threshold !== null && $this->quantity <= $threshold ? 'low' : 'ok';
    }
}
