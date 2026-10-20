<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Sale;
use App\Models\SaleRefund;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SaleRefund>
 */
final class SaleRefundFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * Side-effect free: amounts are zero and the parent sale is not touched.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sale_id' => Sale::factory(),
            'user_id' => User::factory(),
            'reason' => fake()->sentence(),
            'amount' => '0.00',
            'cost_amount' => '0.00',
            'refunded_at' => now(),
        ];
    }
}
