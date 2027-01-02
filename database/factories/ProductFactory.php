<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Store;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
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
            'category_id' => fn (array $attributes) => ProductCategory::factory()->state(
                array_filter([
                    'company_id' => $attributes['company_id'] ?? auth()->user()?->company_id,
                    'store_id' => $attributes['store_id'] ?? auth()->user()?->store_id,
                ], static fn (mixed $value): bool => $value !== null)
            ),
            'tax_class_id' => null,
            'name_en' => fake()->unique()->words(3, true),
            'name_ar' => 'منتج '.fake()->unique()->word(),
            'is_active' => true,
        ];
    }
}
