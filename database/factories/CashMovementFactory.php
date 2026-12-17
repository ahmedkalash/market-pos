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
            'store_id' => Store::factory(),
            'cash_shift_id' => CashShift::factory(),
            'user_id' => User::factory(),
            'type' => CashMovementType::CashIn,
            'amount' => 100.00,
            'reason' => fake()->sentence(3),
        ];
    }
}
