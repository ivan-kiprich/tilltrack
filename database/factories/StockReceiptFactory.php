<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\StockReceipt;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockReceipt>
 */
final class StockReceiptFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'idempotency_key' => fake()->uuid(),
            'note' => fake()->boolean() ? fake()->sentence() : null,
            'received_at' => fake()->dateTimeBetween('-30 days', 'now'),
        ];
    }
}
