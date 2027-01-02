<?php

namespace Database\Factories;

use App\Enums\CashMovementType;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\Company;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CashMovement>
 */
class CashMovementFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'store_id' => fn (array $attributes) => Store::factory()->state(
                array_filter([
                    'company_id' => $attributes['company_id'] ?? auth()->user()?->company_id,
                ], static fn (mixed $value): bool => $value !== null)
            ),
            'cash_shift_id' => fn (array $attributes) => CashShift::factory()->state(
                array_filter([
                    'company_id' => $attributes['company_id'] ?? auth()->user()?->company_id,
                    'store_id' => $attributes['store_id'] ?? auth()->user()?->store_id,
                ], static fn (mixed $value): bool => $value !== null)
            ),
            'user_id' => fn (array $attributes) => User::factory()->state(
                array_filter([
                    'company_id' => $attributes['company_id'] ?? auth()->user()?->company_id,
                ], static fn (mixed $value): bool => $value !== null)
            ),
            'type' => CashMovementType::CashIn,
            'amount' => 100.00,
            'reason' => fake()->sentence(3),
        ];
    }
}
