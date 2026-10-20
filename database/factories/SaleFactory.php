<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\SaleStatus;
use App\Models\Sale;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;
use InvalidArgumentException;

/**
 * @extends Factory<Sale>
 */
final class SaleFactory extends Factory
{
    /**
     * Define the model's default state (a completed sale without items, zero totals).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'status' => SaleStatus::Completed,
            'total_amount' => '0.00',
            'total_cost' => '0.00',
            'sold_at' => now(),
            'idempotency_key' => fake()->uuid(),
            'voided_at' => null,
            'voided_by' => null,
            'void_reason' => null,
        ];
    }

    /**
     * Voided sale with who/when/why.
     */
    public function voided(): static
    {
        return $this->state(fn (): array => [
            'status' => SaleStatus::Voided,
            'voided_at' => now(),
            'voided_by' => User::factory(),
            'void_reason' => fake()->sentence(),
        ]);
    }

    /**
     * Sale time.
     */
    public function soldAt(CarbonInterface $soldAt): static
    {
        return $this->state(fn (): array => ['sold_at' => $soldAt]);
    }

    /**
     * Create $count items and set the totals to their exact sums.
     */
    public function withItems(int $count = 1): static
    {
        if ($count < 1) {
            throw new InvalidArgumentException('A sale needs at least one item.');
        }

        return $this->afterCreating(function (Sale $sale) use ($count): void {
            $total = 0;
            $cost = 0;

            for ($i = 0; $i < $count; $i++) {
                $item = SaleItemFactory::new()->createOne(['sale_id' => $sale->id]);
                $total += Money::toCents($item->line_total);
                $cost += Money::toCents($item->line_cost);
            }

            $sale->forceFill([
                'total_amount' => Money::fromCents($total),
                'total_cost' => Money::fromCents($cost),
            ])->save();
            $sale->unsetRelation('items');
        });
    }
}
