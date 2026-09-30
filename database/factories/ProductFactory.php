<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Product>
 */
final class ProductFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $purchaseCents = fake()->numberBetween(100, 50_000);
        $sellingCents = $purchaseCents + fake()->numberBetween(0, $purchaseCents);

        return [
            'category_id' => Category::factory(),
            'name' => Str::title(rtrim(fake()->unique()->sentence(3, false), '.')),
            'sku' => null,
            'purchase_price' => self::formatCents($purchaseCents),
            'selling_price' => self::formatCents($sellingCents),
            'quantity' => fake()->numberBetween(20, 200),
            'low_stock_threshold' => null,
        ];
    }

    /**
     * Indicate that the product is low on stock (quantity 1).
     *
     * Not possible with an effective threshold of 0.
     */
    public function lowStock(): static
    {
        return $this->state(fn (): array => ['quantity' => 1]);
    }

    /**
     * Indicate that the product is out of stock.
     */
    public function outOfStock(): static
    {
        return $this->state(fn (): array => ['quantity' => 0]);
    }

    /**
     * Indicate that the product has its own low-stock threshold.
     */
    public function withThreshold(int $threshold): static
    {
        return $this->state(fn (): array => ['low_stock_threshold' => $threshold]);
    }

    /**
     * Indicate that the product has a SKU.
     */
    public function withSku(): static
    {
        return $this->state(fn (): array => [
            'sku' => mb_strtoupper(fake()->unique()->bothify('SKU-####-????')),
        ]);
    }

    private static function formatCents(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
