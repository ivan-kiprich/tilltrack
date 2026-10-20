<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Support\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SaleItem>
 */
final class SaleItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * Snapshot columns (name, unit price/cost, line totals) not given explicitly
     * are derived from the product and quantity in configure().
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sale_id' => Sale::factory(),
            'product_id' => Product::factory(),
            'quantity' => fake()->numberBetween(1, 5),
            'refunded_quantity' => 0,
        ];
    }

    /**
     * Fill missing snapshot columns from the product, with exact cent arithmetic.
     */
    public function configure(): static
    {
        return $this->afterMaking(function (SaleItem $item): void {
            $product = Product::query()->withTrashed()->findOrFail($item->product_id);

            $item->product_name ??= $product->name;
            $item->unit_price ??= $product->selling_price;
            $item->unit_cost ??= $product->purchase_price;
            $item->line_total ??= Money::fromCents(Money::toCents((string) $item->unit_price) * $item->quantity);
            $item->line_cost ??= Money::fromCents(Money::toCents((string) $item->unit_cost) * $item->quantity);
        });
    }
}
