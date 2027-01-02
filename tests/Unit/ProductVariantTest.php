<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use Tests\TestCase;

class ProductVariantTest extends TestCase
{
    public function test_is_effectively_active_requires_variant_parent_product_and_store_to_be_active(): void
    {
        $activeStore = new Store(['is_active' => true]);
        $inactiveStore = new Store(['is_active' => false]);
        $activeProduct = new Product(['is_active' => true]);
        $inactiveProduct = new Product(['is_active' => false]);

        $activeAll = (new ProductVariant(['is_active' => true]))
            ->setRelation('product', $activeProduct)
            ->setRelation('store', $activeStore);
        $inactiveVariant = (new ProductVariant(['is_active' => false]))
            ->setRelation('product', $activeProduct)
            ->setRelation('store', $activeStore);
        $inactiveParent = (new ProductVariant(['is_active' => true]))
            ->setRelation('product', $inactiveProduct)
            ->setRelation('store', $activeStore);
        $inactiveStoreVariant = (new ProductVariant(['is_active' => true]))
            ->setRelation('product', $activeProduct)
            ->setRelation('store', $inactiveStore);
        $inactiveBoth = (new ProductVariant(['is_active' => false]))
            ->setRelation('product', $inactiveProduct)
            ->setRelation('store', $activeStore);
        $missingProduct = (new ProductVariant(['is_active' => true]))
            ->setRelation('product', null)
            ->setRelation('store', $activeStore);
        $missingStore = (new ProductVariant(['is_active' => true]))
            ->setRelation('product', $activeProduct)
            ->setRelation('store', null);

        $this->assertTrue($activeAll->isActive());
        $this->assertFalse($activeAll->isInactive());
        $this->assertTrue($activeAll->isEffectivelyActive());
        $this->assertFalse($activeAll->isEffectivelyInactive());

        $this->assertFalse($inactiveVariant->isActive());
        $this->assertTrue($inactiveVariant->isInactive());
        $this->assertFalse($inactiveVariant->isEffectivelyActive());
        $this->assertTrue($inactiveVariant->isEffectivelyInactive());

        $this->assertTrue($inactiveParent->isActive());
        $this->assertFalse($inactiveParent->isEffectivelyActive());
        $this->assertTrue($inactiveParent->isEffectivelyInactive());

        $this->assertTrue($inactiveStoreVariant->isActive());
        $this->assertFalse($inactiveStoreVariant->isEffectivelyActive());
        $this->assertTrue($inactiveStoreVariant->isEffectivelyInactive());

        $this->assertFalse($inactiveBoth->isEffectivelyActive());
        $this->assertTrue($inactiveBoth->isEffectivelyInactive());
        $this->assertFalse($missingProduct->isEffectivelyActive());
        $this->assertTrue($missingProduct->isEffectivelyInactive());
        $this->assertFalse($missingStore->isEffectivelyActive());
        $this->assertTrue($missingStore->isEffectivelyInactive());
    }
}
