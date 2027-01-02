<?php

namespace Tests\Unit\ActiveLifecycle;

use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InvoiceExtraItemPreset;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EffectiveActiveStatusTest extends TestCase
{
    /**
     * @return array<string, array{bool, bool, bool, bool}>
     */
    public static function threeLevelTruthTableProvider(): array
    {
        return [
            'store=true, product=true, variant=true' => [true, true, true, true],
            'store=true, product=true, variant=false' => [true, true, false, false],
            'store=true, product=false, variant=true' => [true, false, true, false],
            'store=true, product=false, variant=false' => [true, false, false, false],
            'store=false, product=true, variant=true' => [false, true, true, false],
            'store=false, product=true, variant=false' => [false, true, false, false],
            'store=false, product=false, variant=true' => [false, false, true, false],
            'store=false, product=false, variant=false' => [false, false, false, false],
        ];
    }

    #[DataProvider('threeLevelTruthTableProvider')]
    public function test_product_variant_three_level_effective_active_truth_table(
        bool $storeActive,
        bool $productActive,
        bool $variantActive,
        bool $expected,
    ): void {
        $store = new Store(['is_active' => $storeActive]);
        $product = new Product(['is_active' => $productActive]);

        $variant = (new ProductVariant(['is_active' => $variantActive]))
            ->setRelation('product', $product)
            ->setRelation('store', $store);

        $this->assertSame($variantActive, $variant->isActive());
        $this->assertSame(! $variantActive, $variant->isInactive());
        $this->assertSame($expected, $variant->isEffectivelyActive());
        $this->assertSame(! $expected, $variant->isEffectivelyInactive());
        // Raw persisted column is never mutated or overridden
        $this->assertSame($variantActive, (bool) $variant->is_active);
    }

    public function test_product_variant_null_relation_edge_cases_return_false(): void
    {
        $activeStore = new Store(['is_active' => true]);
        $activeProduct = new Product(['is_active' => true]);

        $missingProduct = (new ProductVariant(['is_active' => true]))
            ->setRelation('product', null)
            ->setRelation('store', $activeStore);

        $missingStore = (new ProductVariant(['is_active' => true]))
            ->setRelation('product', $activeProduct)
            ->setRelation('store', null);

        $missingBoth = (new ProductVariant(['is_active' => true]))
            ->setRelation('product', null)
            ->setRelation('store', null);

        $this->assertFalse($missingProduct->isEffectivelyActive());
        $this->assertFalse($missingStore->isEffectivelyActive());
        $this->assertFalse($missingBoth->isEffectivelyActive());
    }

    /**
     * @return array<string, array{bool, bool, bool}>
     */
    public static function twoLevelTruthTableProvider(): array
    {
        return [
            'store=true, record=true' => [true, true, true],
            'store=true, record=false' => [true, false, false],
            'store=false, record=true' => [false, true, false],
            'store=false, record=false' => [false, false, false],
        ];
    }

    #[DataProvider('twoLevelTruthTableProvider')]
    public function test_all_five_two_level_models_follow_store_inheritance_truth_table(
        bool $storeActive,
        bool $recordActive,
        bool $expected,
    ): void {
        $store = new Store(['is_active' => $storeActive]);

        $product = (new Product(['is_active' => $recordActive]))->setRelation('store', $store);
        $category = (new ProductCategory(['is_active' => $recordActive]))->setRelation('store', $store);
        $destination = (new ShippingDestination(['is_active' => $recordActive]))->setRelation('store', $store);
        $preset = (new InvoiceExtraItemPreset(['is_active' => $recordActive]))->setRelation('store', $store);
        $storeUser = (new User(['company_id' => 1, 'store_id' => 10, 'is_active' => $recordActive]))->setRelation('store', $store);

        $this->assertSame($recordActive, $product->isActive());
        $this->assertSame(! $recordActive, $product->isInactive());
        $this->assertSame($expected, $product->isEffectivelyActive());
        $this->assertSame(! $expected, $product->isEffectivelyInactive());
        $this->assertSame($expected, $category->isEffectivelyActive());
        $this->assertSame(! $expected, $category->isEffectivelyInactive());
        $this->assertSame($expected, $destination->isEffectivelyActive());
        $this->assertSame(! $expected, $destination->isEffectivelyInactive());
        $this->assertSame($expected, $preset->isEffectivelyActive());
        $this->assertSame(! $expected, $preset->isEffectivelyInactive());
        $this->assertSame($expected, $storeUser->isEffectivelyActive());
        $this->assertSame(! $expected, $storeUser->isEffectivelyInactive());

        // Raw is_active remains untouched
        $this->assertSame($recordActive, (bool) $product->is_active);
        $this->assertSame($recordActive, (bool) $category->is_active);
        $this->assertSame($recordActive, (bool) $destination->is_active);
        $this->assertSame($recordActive, (bool) $preset->is_active);
        $this->assertSame($recordActive, (bool) $storeUser->is_active);
    }

    public function test_two_level_models_with_null_store_relation_return_false_while_company_level_user_uses_own_flag(): void
    {
        $product = (new Product(['is_active' => true]))->setRelation('store', null);
        $category = (new ProductCategory(['is_active' => true]))->setRelation('store', null);
        $destination = (new ShippingDestination(['is_active' => true]))->setRelation('store', null);
        $preset = (new InvoiceExtraItemPreset(['is_active' => true]))->setRelation('store', null);
        $orphanStoreUser = (new User(['company_id' => 1, 'store_id' => 99, 'is_active' => true]))->setRelation('store', null);

        $this->assertFalse($product->isEffectivelyActive());
        $this->assertFalse($category->isEffectivelyActive());
        $this->assertFalse($destination->isEffectivelyActive());
        $this->assertFalse($preset->isEffectivelyActive());
        $this->assertFalse($orphanStoreUser->isEffectivelyActive());

        $activeCompanyUser = (new User(['company_id' => 1, 'store_id' => null, 'is_active' => true]))->setRelation('store', null);
        $inactiveCompanyUser = (new User(['company_id' => 1, 'store_id' => null, 'is_active' => false]))->setRelation('store', null);

        $this->assertTrue($activeCompanyUser->isEffectivelyActive());
        $this->assertFalse($inactiveCompanyUser->isEffectivelyActive());
    }

    public function test_all_one_level_models_follow_two_case_truth_table(): void
    {
        foreach ([Store::class, Brand::class, Customer::class, Vendor::class, Company::class, Plan::class] as $modelClass) {
            $active = new $modelClass(['is_active' => true]);
            $inactive = new $modelClass(['is_active' => false]);

            $this->assertTrue($active->isActive(), "{$modelClass} active should return true for isActive().");
            $this->assertFalse($active->isInactive(), "{$modelClass} active should return false for isInactive().");
            $this->assertTrue($active->isEffectivelyActive(), "{$modelClass} active should be effectively active.");
            $this->assertFalse($active->isEffectivelyInactive(), "{$modelClass} active should not be effectively inactive.");

            $this->assertFalse($inactive->isActive(), "{$modelClass} inactive should return false for isActive().");
            $this->assertTrue($inactive->isInactive(), "{$modelClass} inactive should return true for isInactive().");
            $this->assertFalse($inactive->isEffectivelyActive(), "{$modelClass} inactive should not be effectively active.");
            $this->assertTrue($inactive->isEffectivelyInactive(), "{$modelClass} inactive should be effectively inactive.");
        }
    }
}
