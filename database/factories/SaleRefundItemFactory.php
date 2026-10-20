<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SaleItem;
use App\Models\SaleRefund;
use App\Models\SaleRefundItem;
use App\Support\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SaleRefundItem>
 */
final class SaleRefundItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * Side-effect free: the sale item's refunded_quantity and the parent
     * refund's amounts are not touched. Missing amounts and the refund are
     * derived from the sale item in configure().
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sale_item_id' => SaleItem::factory(),
            'returned_to_stock' => true,
        ];
    }

    /**
     * Resolve the refund (same sale as the item), quantity and amounts from the sale item.
     */
    public function configure(): static
    {
        return $this->afterMaking(function (SaleRefundItem $refundItem): void {
            $saleItem = SaleItem::query()->findOrFail($refundItem->sale_item_id);

            $refundItem->quantity ??= fake()->numberBetween(1, max(1, $saleItem->quantity));
            $refundItem->amount ??= Money::fromCents(Money::toCents((string) $saleItem->unit_price) * $refundItem->quantity);
            $refundItem->cost_amount ??= Money::fromCents(Money::toCents((string) $saleItem->unit_cost) * $refundItem->quantity);

            if ($refundItem->getAttribute('sale_refund_id') === null) {
                $refundItem->sale_refund_id = SaleRefund::factory()->create(['sale_id' => $saleItem->sale_id])->id;
            }
        });
    }
}
