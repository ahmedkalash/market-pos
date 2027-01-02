<?php

namespace Database\Factories;

use App\Enums\SaleReturnStatus;
use App\Models\Company;
use App\Models\Customer;
use App\Models\SaleInvoice;
use App\Models\SaleReturnInvoice;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SaleReturnInvoice>
 */
class SaleReturnInvoiceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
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
            'customer_id' => fn (array $attributes) => Customer::factory()->state(
                array_filter([
                    'company_id' => $attributes['company_id'] ?? auth()->user()?->company_id,
                ], static fn (mixed $value): bool => $value !== null)
            ),
            'original_invoice_id' => fn (array $attributes) => SaleInvoice::factory()->state(
                array_filter([
                    'company_id' => $attributes['company_id'] ?? auth()->user()?->company_id,
                    'store_id' => $attributes['store_id'] ?? auth()->user()?->store_id,
                ], static fn (mixed $value): bool => $value !== null)
            ),
            'return_number' => 'SR-'.date('Y').'-'.str_pad((string) $this->faker->unique()->numberBetween(1, 999999), 6, '0', STR_PAD_LEFT),
            'status' => SaleReturnStatus::Draft,
            'return_reason' => $this->faker->sentence(),
            'items_refund_total' => 0,
            'extra_items_total' => 0,
            'total_refund_amount' => 0,
            'notes' => $this->faker->optional()->paragraph(),
            'returned_at' => now()->toDateString(),
            'created_by' => fn (array $attributes) => User::factory()->state(
                array_filter([
                    'company_id' => $attributes['company_id'] ?? auth()->user()?->company_id,
                ], static fn (mixed $value): bool => $value !== null)
            ),
        ];
    }

    public function finalized(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => SaleReturnStatus::Finalized,
            'finalized_at' => now(),
            'finalized_by' => fn (array $resolvedAttributes) => User::factory()->state(
                array_filter([
                    'company_id' => $resolvedAttributes['company_id'] ?? auth()->user()?->company_id,
                ], static fn (mixed $value): bool => $value !== null)
            ),
        ]);
    }
}
