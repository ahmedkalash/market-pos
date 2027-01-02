<?php

namespace Database\Factories;

use App\Enums\CashShiftStatus;
use App\Models\CashShift;
use App\Models\Company;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CashShift>
 */
class CashShiftFactory extends Factory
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
            'user_id' => fn (array $attributes) => User::factory()->state(
                array_filter([
                    'company_id' => $attributes['company_id'] ?? auth()->user()?->company_id,
                ], static fn (mixed $value): bool => $value !== null)
            ),
            'closed_by' => null,
            'status' => CashShiftStatus::Open,
            'open_lock' => 1,
            'opening_float' => 500.00,
            'expected_cash' => null,
            'actual_cash' => null,
            'variance' => null,
            'opened_at' => now(),
            'closed_at' => null,
            'notes' => null,
        ];
    }

    public function closed(float $actualCash = 500.00, ?float $expectedCash = null): static
    {
        return $this->state(function (array $attributes) use ($actualCash, $expectedCash): array {
            $openingFloat = (float) ($attributes['opening_float'] ?? 0);
            $resolvedExpected = round($expectedCash ?? $openingFloat, 2);
            $resolvedActual = round($actualCash, 2);

            return [
                'status' => CashShiftStatus::Closed,
                'open_lock' => null,
                'closed_by' => fn (array $resolvedAttributes) => is_numeric($resolvedAttributes['user_id'] ?? null)
                    ? (int) $resolvedAttributes['user_id']
                    : User::factory()->state(
                        array_filter([
                            'company_id' => $resolvedAttributes['company_id'] ?? auth()->user()?->company_id,
                        ], static fn (mixed $value): bool => $value !== null)
                    ),
                'expected_cash' => $resolvedExpected,
                'actual_cash' => $resolvedActual,
                'variance' => round($resolvedActual - $resolvedExpected, 2),
                'closed_at' => now(),
            ];
        });
    }
}
