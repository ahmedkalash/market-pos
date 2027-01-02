<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Store;
use App\Models\UnitOfMeasure;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UnitOfMeasure>
 */
class UnitOfMeasureFactory extends Factory
{
    protected $model = UnitOfMeasure::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $units = ['Piece', 'Kilogram', 'Gram', 'Liter', 'Milliliter', 'Box', 'Pack', 'Carton'];
        $abbreviations = ['pc', 'kg', 'g', 'L', 'mL', 'box', 'pk', 'ctn'];
        $index = array_rand($units);

        return [
            'company_id' => Company::factory(),
            'store_id' => fn (array $attributes) => Store::factory()->state(
                array_filter([
                    'company_id' => $attributes['company_id'] ?? auth()->user()?->company_id,
                ], static fn (mixed $value): bool => $value !== null)
            ),
            'name_en' => $units[$index],
            'name_ar' => 'وحدة '.fake()->unique()->word(),
            'abbreviation_en' => $abbreviations[$index],
            'abbreviation_ar' => $abbreviations[$index],
            'allow_decimals' => false,
            'allowed_decimals' => 0,
        ];
    }

    public function allowingDecimals(int $decimals = UnitOfMeasure::MAX_ALLOWED_DECIMALS): static
    {
        return $this->state(fn (array $attributes): array => [
            'allow_decimals' => true,
            'allowed_decimals' => max(1, min(UnitOfMeasure::MAX_ALLOWED_DECIMALS, $decimals)),
        ]);
    }

    public function integerOnly(): static
    {
        return $this->state(fn (array $attributes): array => [
            'allow_decimals' => false,
            'allowed_decimals' => 0,
        ]);
    }
}
