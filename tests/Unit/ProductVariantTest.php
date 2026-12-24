<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Models\ProductVariant;
use Tests\TestCase;

class ProductVariantTest extends TestCase
{
    public function test_is_fully_active_requires_both_variant_and_parent_product_to_be_active(): void
    {
        $activeProduct = new Product(['is_active' => true]);
        $inactiveProduct = new Product(['is_active' => false]);

        $activeBoth = (new ProductVariant(['is_active' => true]))->setRelation('product', $activeProduct);
        $inactiveVariant = (new ProductVariant(['is_active' => false]))->setRelation('product', $activeProduct);
        $inactiveParent = (new ProductVariant(['is_active' => true]))->setRelation('product', $inactiveProduct);
        $inactiveBoth = (new ProductVariant(['is_active' => false]))->setRelation('product', $inactiveProduct);
        $missingProduct = (new ProductVariant(['is_active' => true]))->setRelation('product', null);

        $this->assertTrue($activeBoth->isFullyActive());
        $this->assertFalse($inactiveVariant->isFullyActive());
        $this->assertFalse($inactiveParent->isFullyActive());
        $this->assertFalse($inactiveBoth->isFullyActive());
        $this->assertFalse($missingProduct->isFullyActive());
    }
}
