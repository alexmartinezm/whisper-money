<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\ForecastTransferAdjustment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ForecastTransferAdjustment>
 */
class ForecastTransferAdjustmentFactory extends Factory
{
    /**
     * Define the model's default state: the transfer stopped from this
     * month on.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'from_account_id' => fn (array $attributes) => Account::factory()->state(['user_id' => $attributes['user_id']]),
            'to_account_id' => fn (array $attributes) => Account::factory()->state(['user_id' => $attributes['user_id']]),
            'starts_on' => now()->startOfMonth()->toDateString(),
            'amount' => 0,
        ];
    }
}
