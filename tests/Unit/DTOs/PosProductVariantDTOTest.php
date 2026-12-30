<?php

namespace Tests\Unit\DTOs;

use App\DTOs\Pos\PosProductVariantDTO;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Tests\TestCase;

class PosProductVariantDTOTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $store;

    private ProductCategory $category;

    private TaxClass $taxClass;

    private UnitOfMeasure $uom;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.bilingual_enabled', true);
        $this->company = Company::factory()->create();
        $this->store = Store::factory()->create(['company_id' => $this->company->id]);
        $this->category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $this->taxClass = TaxClass::factory()->create([
            'company_id' => $this->company->id,
        ]);
        $this->uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name_en' => 'Bottle',
            'name_ar' => 'زجاجة',
        ]);
    }

    /**
     * @param  array<string, mixed>  $productOverrides
     * @param  array<string, mixed>  $variantOverrides
     * @param  array<int, string>  $barcodes
     */
    private function createVariant(
        array $productOverrides = [],
        array $variantOverrides = [],
        array $barcodes = ['6281001234567', 'SKU-MILK-1L'],
    ): ProductVariant {
        $product = Product::factory()->create(array_merge([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'category_id' => $this->category->id,
            'tax_class_id' => $this->taxClass->id,
            'name_en' => 'Almarai Fresh Milk',
            'name_ar' => 'حليب المراعي طازج',
            'is_active' => true,
        ], $productOverrides));

        $variant = ProductVariant::factory()->create(array_merge([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $this->uom->id,
            'name_en' => '1 Liter',
            'name_ar' => '1 لتر',
            'retail_price' => 45.50,
            'retail_is_price_negotiable' => true,
            'min_retail_price' => 40.00,
            'wholesale_enabled' => true,
            'wholesale_price' => 38.00,
            'wholesale_is_price_negotiable' => true,
            'min_wholesale_price' => 35.00,
            'wholesale_qty_threshold' => 12.000,
            'quantity' => 25.000,
            'is_active' => true,
        ], $variantOverrides));

        foreach ($barcodes as $code) {
            ProductBarcode::create([
                'product_variant_id' => $variant->id,
                'barcode' => $code,
            ]);
        }

        return $variant->fresh(['product.category', 'unitOfMeasure', 'barcodes']);
    }

    public function test_from_model_builds_complete_arrayable_payload(): void
    {
        App::setLocale('en');
        $variant = $this->createVariant();

        $dto = PosProductVariantDTO::fromModel($variant);
        $this->assertInstanceOf(Arrayable::class, $dto);

        $array = $dto->toArray();
        $this->assertSame([
            'id',
            'product_id',
            'category_id',
            'name',
            'price',
            'wholesale_price',
            'wholesale_enabled',
            'retail_is_price_negotiable',
            'min_retail_price',
            'wholesale_is_price_negotiable',
            'min_wholesale_price',
            'wholesale_qty_threshold',
            'uom_name',
            'allow_decimals',
            'allowed_decimals',
            'stock',
            'barcodes',
            'image',
            'is_active',
        ], array_keys($array));

        $this->assertSame($variant->id, $array['id']);
        $this->assertSame($variant->product_id, $array['product_id']);
        $this->assertSame($this->category->id, $array['category_id']);
        $this->assertSame('Almarai Fresh Milk - 1 Liter', $array['name']);
        $this->assertSame(45.5, $array['price']);
        $this->assertSame(38.0, $array['wholesale_price']);
        $this->assertTrue($array['wholesale_enabled']);
        $this->assertTrue($array['retail_is_price_negotiable']);
        $this->assertSame(40.0, $array['min_retail_price']);
        $this->assertTrue($array['wholesale_is_price_negotiable']);
        $this->assertSame(35.0, $array['min_wholesale_price']);
        $this->assertSame(12.0, $array['wholesale_qty_threshold']);
        $this->assertSame('Bottle', $array['uom_name']);
        $this->assertFalse($array['allow_decimals']);
        $this->assertSame(0, $array['allowed_decimals']);
        $this->assertSame(25.0, $array['stock']);
        $this->assertEqualsCanonicalizing(['6281001234567', 'SKU-MILK-1L'], $array['barcodes']);
        $this->assertNull($array['image']);
        $this->assertTrue($array['is_active']);
    }

    public function test_is_active_requires_both_variant_and_parent_product_to_be_active(): void
    {
        $activeBoth = $this->createVariant(barcodes: ['8000000000001']);
        $inactiveVariant = $this->createVariant(variantOverrides: ['is_active' => false], barcodes: ['8000000000002']);
        $inactiveProduct = $this->createVariant(productOverrides: ['is_active' => false], barcodes: ['8000000000003']);
        $inactiveBoth = $this->createVariant(productOverrides: ['is_active' => false], variantOverrides: ['is_active' => false], barcodes: ['8000000000004']);

        $this->assertTrue(PosProductVariantDTO::fromModel($activeBoth)->isActive);
        $this->assertFalse(PosProductVariantDTO::fromModel($inactiveVariant)->isActive);
        $this->assertFalse(PosProductVariantDTO::fromModel($inactiveProduct)->isActive);
        $this->assertFalse(PosProductVariantDTO::fromModel($inactiveBoth)->isActive);
    }

    public function test_localization_parity_between_english_and_arabic(): void
    {
        $variant = $this->createVariant(barcodes: ['8000000000009']);

        App::setLocale('en');
        $en = PosProductVariantDTO::fromModel($variant)->toArray();
        $this->assertSame('Almarai Fresh Milk - 1 Liter', $en['name']);
        $this->assertSame('Bottle', $en['uom_name']);

        App::setLocale('ar');
        $ar = PosProductVariantDTO::fromModel($variant->fresh(['product.category', 'unitOfMeasure', 'barcodes']))->toArray();
        $this->assertSame('حليب المراعي طازج - 1 لتر', $ar['name']);
        $this->assertSame('زجاجة', $ar['uom_name']);
    }

    public function test_to_cart_item_array_maps_variant_keys_and_merges_line_metadata(): void
    {
        App::setLocale('en');
        $decimalUom = UnitOfMeasure::factory()->allowingDecimals(3)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name_en' => 'Kilogram',
            'name_ar' => 'كيلوجرام',
        ]);
        $variant = $this->createVariant(
            variantOverrides: [
                'uom_id' => $decimalUom->id,
                'quantity' => 2.500,
                'is_active' => false,
            ],
            barcodes: ['8000000000010'],
        );

        $dto = PosProductVariantDTO::fromModel($variant);
        $cartItem = $dto->toCartItemArray(
            qty: 3.25,
            priceType: 'wholesale',
            discountType: 'percentage',
            discountAmount: 10.5,
            stockWarning: true,
        );

        $this->assertArrayNotHasKey('id', $cartItem);
        $this->assertArrayNotHasKey('price', $cartItem);

        $this->assertSame([
            'variant_id',
            'retail_price',
            'product_id',
            'category_id',
            'name',
            'wholesale_price',
            'wholesale_enabled',
            'retail_is_price_negotiable',
            'min_retail_price',
            'wholesale_is_price_negotiable',
            'min_wholesale_price',
            'wholesale_qty_threshold',
            'uom_name',
            'allow_decimals',
            'allowed_decimals',
            'stock',
            'barcodes',
            'image',
            'is_active',
            'qty',
            'priceType',
            'discountType',
            'discountAmount',
            'stock_warning',
        ], array_keys($cartItem));

        $this->assertSame($variant->id, $cartItem['variant_id']);
        $this->assertSame(45.5, $cartItem['retail_price']);
        $this->assertSame(38.0, $cartItem['wholesale_price']);
        $this->assertSame('Kilogram', $cartItem['uom_name']);
        $this->assertTrue($cartItem['allow_decimals']);
        $this->assertSame(3, $cartItem['allowed_decimals']);
        $this->assertSame(2.5, $cartItem['stock']);
        $this->assertFalse($cartItem['is_active']);
        $this->assertSame(3.25, $cartItem['qty']);
        $this->assertSame('wholesale', $cartItem['priceType']);
        $this->assertSame('percentage', $cartItem['discountType']);
        $this->assertSame(10.5, $cartItem['discountAmount']);
        $this->assertTrue($cartItem['stock_warning']);
    }
}
