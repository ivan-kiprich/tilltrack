<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\StockAdjustmentReason;
use App\Enums\StockMovementType;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockMovement>
 */
final class StockMovementFactory extends Factory
{
    /**
     * Define the model's default state (a stock-in against a receipt).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $change = fake()->numberBetween(1, 50);

        return [
            'product_id' => Product::factory(),
            'user_id' => User::factory(),
            'type' => StockMovementType::StockIn,
            'quantity_change' => $change,
            'quantity_after' => $change + fake()->numberBetween(0, 100),
            'reason' => null,
            'note' => null,
            'reference_type' => 'stock_receipt',
            'reference_id' => StockReceipt::factory(),
        ];
    }

    /**
     * Initial stock: no reference, no reason, positive change.
     */
    public function initial(): static
    {
        return $this->state(function (): array {
            $change = fake()->numberBetween(1, 50);

            return [
                'type' => StockMovementType::Initial,
                'quantity_change' => $change,
                'quantity_after' => $change,
                'reason' => null,
                'reference_type' => null,
                'reference_id' => null,
            ];
        });
    }

    /**
     * Stock-in against a receipt (a new one when not given).
     */
    public function stockIn(?StockReceipt $receipt = null): static
    {
        return $this->state(fn (): array => [
            'type' => StockMovementType::StockIn,
            'reason' => null,
            'reference_type' => 'stock_receipt',
            'reference_id' => $receipt instanceof StockReceipt ? $receipt->getKey() : StockReceipt::factory(),
        ]);
    }

    /**
     * Manual adjustment with a reason and a signed change.
     */
    public function adjustment(?StockAdjustmentReason $reason = null): static
    {
        return $this->state(function () use ($reason): array {
            $change = fake()->numberBetween(-10, 10) ?: 1;

            return [
                'type' => StockMovementType::Adjustment,
                'quantity_change' => $change,
                'quantity_after' => 20 + $change,
                'reason' => $reason ?? fake()->randomElement(StockAdjustmentReason::cases()),
                'reference_type' => null,
                'reference_id' => null,
            ];
        });
    }

    /**
     * Import movement: no reference, positive change.
     */
    public function import(): static
    {
        return $this->state(function (): array {
            $change = fake()->numberBetween(1, 50);

            return [
                'type' => StockMovementType::Import,
                'quantity_change' => $change,
                'quantity_after' => $change,
                'reason' => null,
                'reference_type' => null,
                'reference_id' => null,
            ];
        });
    }

    /**
     * Negative adjustment that still leaves a non-negative balance.
     */
    public function negative(): static
    {
        return $this->state(function (): array {
            $change = -fake()->numberBetween(1, 10);

            return [
                'type' => StockMovementType::Adjustment,
                'quantity_change' => $change,
                'quantity_after' => fake()->numberBetween(0, 50),
                'reason' => StockAdjustmentReason::Damaged,
                'reference_type' => null,
                'reference_id' => null,
            ];
        });
    }

    /**
     * Movement whose author has been removed.
     */
    public function withoutUser(): static
    {
        return $this->state(fn (): array => ['user_id' => null]);
    }
}
