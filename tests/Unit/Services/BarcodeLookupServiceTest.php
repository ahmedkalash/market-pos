<?php

namespace Tests\Unit\Services;

use App\DTOs\BarcodeLookupResultDTO;
use App\Enums\BarcodeScanStatus;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Services\BarcodeLookupService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BarcodeLookupServiceTest extends TestCase
{
    use RefreshDatabase;

    private BarcodeLookupService $service;

    private Company $company;

    private Store $store;

    private ProductCategory $category;

    private TaxClass $taxClass;

    private UnitOfMeasure $uom;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.bilingual_enabled', true);
        $this->service = BarcodeLookupService::make();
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
    private function createVariantWithBarcodes(
        array $productOverrides = [],
        array $variantOverrides = [],
        array $barcodes = ['6281001234567'],
        ?Company $company = null,
        ?Store $store = null,
    ): ProductVariant {
        $targetCompany = $company ?? $this->company;
        $targetStore = $store ?? $this->store;

        $targetCategory = $targetStore->id === $this->store->id
            ? $this->category
            : ProductCategory::factory()->create([
                'company_id' => $targetCompany->id,
                'store_id' => $targetStore->id,
            ]);

        $targetTaxClass = $targetCompany->id === $this->company->id
            ? $this->taxClass
            : TaxClass::factory()->create([
                'company_id' => $targetCompany->id,
            ]);

        $targetUom = $targetStore->id === $this->store->id
            ? $this->uom
            : UnitOfMeasure::factory()->create([
                'company_id' => $targetCompany->id,
                'store_id' => $targetStore->id,
                'name_en' => 'Bottle',
                'name_ar' => 'زجاجة',
            ]);

        $product = Product::factory()->create(array_merge([
            'company_id' => $targetCompany->id,
            'store_id' => $targetStore->id,
            'category_id' => $targetCategory->id,
            'tax_class_id' => $targetTaxClass->id,
            'name_en' => 'Almarai Fresh Milk',
            'name_ar' => 'حليب المراعي طازج',
            'is_active' => true,
        ], $productOverrides));

        $variant = ProductVariant::factory()->create(array_merge([
            'company_id' => $targetCompany->id,
            'store_id' => $targetStore->id,
            'product_id' => $product->id,
            'uom_id' => $targetUom->id,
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

    public function test_normalize_trims_spaces_and_strips_control_characters(): void
    {
        $this->assertSame('6281001234567', $this->service->normalize("  6281001234567\r\n  "));
        $this->assertSame('6281001234567', $this->service->normalize("\t\x00628100\x1B1234567\x7F\n"));
        $this->assertSame('', $this->service->normalize("   \r\n\t\x00\x1B\x7F   "));
        $this->assertSame('', $this->service->normalize(''));
    }

    public function test_normalize_converts_arabic_indic_and_persian_digits_and_preserves_separators(): void
    {
        $this->assertSame('0123456789', $this->service->normalize('٠١٢٣٤٥٦٧٨٩'));
        $this->assertSame('0123456789', $this->service->normalize('۰۱۲۳۴۵۶۷۸۹'));
        $this->assertSame('SKU-628100_A/1', $this->service->normalize("  SKU-٦٢٨١٠٠_A/۱\r\n"));
    }

    public function test_exact_lookup_supports_all_barcode_formats_and_returns_typed_dto(): void
    {
        App::setLocale('en');

        $longBarcode = str_repeat('9', 255);
        $formats = [
            'EAN-13' => '6281001234567',
            'EAN-8' => '96385074',
            'UPC-A' => '036000291452',
            'Code-128' => 'SKU-2026_AB/123',
            'QR' => 'QR:PRODUCT:ITEM-42',
            'Max-255' => $longBarcode,
        ];

        foreach ($formats as $label => $code) {
            $variant = $this->createVariantWithBarcodes(
                productOverrides: ['name_en' => "Product {$label}"],
                variantOverrides: ['name_en' => "Variant {$label}"],
                barcodes: [$code],
            );

            $result = $this->service->lookup($code, $this->store->id);

            $this->assertInstanceOf(BarcodeLookupResultDTO::class, $result);
            $this->assertTrue($result->isFound(), "Failed for format {$label}");
            $this->assertSame(BarcodeScanStatus::Found, $result->status);
            $this->assertSame($code, $result->barcode);
            $this->assertSame($variant->id, $result->variant?->id);
            $this->assertSame("Product {$label} - Variant {$label}", $result->productName());
            $this->assertSame(25.0, $result->stock());
        }
    }

    public function test_multiple_barcodes_on_same_variant_all_resolve_identically(): void
    {
        $codes = ['6281000000001', '6281000000002', 'ALT-SKU-003'];
        $variant = $this->createVariantWithBarcodes(barcodes: $codes);

        foreach ($codes as $code) {
            $result = $this->service->lookup($code, $this->store->id);

            $this->assertTrue($result->isFound());
            $this->assertSame($code, $result->barcode);
            $this->assertSame($variant->id, $result->variant?->id);
            $this->assertEqualsCanonicalizing($codes, $result->variant?->getAllBarcodesAsArray());
        }
    }

    public function test_stock_boundary_matrix(): void
    {
        $this->createVariantWithBarcodes(variantOverrides: ['quantity' => 10.000], barcodes: ['1111111111111']);
        $this->createVariantWithBarcodes(variantOverrides: ['quantity' => 0.250], barcodes: ['2222222222222']);
        $this->createVariantWithBarcodes(variantOverrides: ['quantity' => 0.000], barcodes: ['3333333333333']);
        $this->createVariantWithBarcodes(variantOverrides: ['quantity' => -1.000], barcodes: ['4444444444444']);

        $intStock = $this->service->lookup('1111111111111', $this->store->id);
        $this->assertTrue($intStock->isFound());
        $this->assertSame(10.0, $intStock->stock());

        $decimalStock = $this->service->lookup('2222222222222', $this->store->id);
        $this->assertTrue($decimalStock->isFound());
        $this->assertSame(0.25, $decimalStock->stock());

        $zeroStock = $this->service->lookup('3333333333333', $this->store->id);
        $this->assertFalse($zeroStock->isFound());
        $this->assertSame(BarcodeScanStatus::OutOfStock, $zeroStock->status);
        $this->assertNotEmpty($zeroStock->productName());
        $this->assertSame(0.0, $zeroStock->stock());

        $negativeStock = $this->service->lookup('4444444444444', $this->store->id);
        $this->assertFalse($negativeStock->isFound());
        $this->assertSame(BarcodeScanStatus::OutOfStock, $negativeStock->status);
        $this->assertNotEmpty($negativeStock->productName());
        $this->assertSame(-1.0, $negativeStock->stock());
    }

    public function test_active_inactive_matrix_and_precedence_over_out_of_stock(): void
    {
        $this->createVariantWithBarcodes(
            productOverrides: ['is_active' => true],
            variantOverrides: ['is_active' => true, 'quantity' => 5],
            barcodes: ['5000000000001'],
        );
        $this->createVariantWithBarcodes(
            productOverrides: ['is_active' => true],
            variantOverrides: ['is_active' => false, 'quantity' => 5],
            barcodes: ['5000000000002'],
        );
        $this->createVariantWithBarcodes(
            productOverrides: ['is_active' => false],
            variantOverrides: ['is_active' => true, 'quantity' => 5],
            barcodes: ['5000000000003'],
        );
        $this->createVariantWithBarcodes(
            productOverrides: ['is_active' => false],
            variantOverrides: ['is_active' => false, 'quantity' => 5],
            barcodes: ['5000000000004'],
        );
        $this->createVariantWithBarcodes(
            productOverrides: ['is_active' => true],
            variantOverrides: ['is_active' => false, 'quantity' => 0],
            barcodes: ['5000000000005'],
        );

        $this->assertSame(BarcodeScanStatus::Found, $this->service->lookup('5000000000001', $this->store->id)->status);
        $this->assertSame(BarcodeScanStatus::Inactive, $this->service->lookup('5000000000002', $this->store->id)->status);
        $this->assertSame(BarcodeScanStatus::Inactive, $this->service->lookup('5000000000003', $this->store->id)->status);
        $this->assertSame(BarcodeScanStatus::Inactive, $this->service->lookup('5000000000004', $this->store->id)->status);

        $inactiveAndZero = $this->service->lookup('5000000000005', $this->store->id);
        $this->assertSame(BarcodeScanStatus::Inactive, $inactiveAndZero->status);
        $this->assertSame(0.0, $inactiveAndZero->stock());
    }

    public function test_localization_parity_between_english_and_arabic(): void
    {
        $this->createVariantWithBarcodes(barcodes: ['6281009988776']);

        App::setLocale('en');
        $enLookup = $this->service->lookup('6281009988776', $this->store->id);
        $this->assertSame('Almarai Fresh Milk - 1 Liter', $enLookup->productName());

        App::setLocale('ar');
        $arLookup = $this->service->lookup('6281009988776', $this->store->id);
        $this->assertSame('حليب المراعي طازج - 1 لتر', $arLookup->productName());
    }

    public function test_security_exact_match_and_multi_tenant_isolation(): void
    {
        $otherStore = Store::factory()->create(['company_id' => $this->company->id]);
        $otherCompany = Company::factory()->create();
        $otherCompanyStore = Store::factory()->create(['company_id' => $otherCompany->id]);

        $this->createVariantWithBarcodes(barcodes: ['6281001234567']);
        $this->createVariantWithBarcodes(barcodes: ['6281002222222'], store: $otherStore);
        $this->createVariantWithBarcodes(
            barcodes: ['6281003333333'],
            company: $otherCompany,
            store: $otherCompanyStore,
        );

        // Same company, different store -> NotFound
        $otherStoreResult = $this->service->lookup('6281002222222', $this->store->id);
        $this->assertSame(BarcodeScanStatus::NotFound, $otherStoreResult->status);
        $this->assertNull($otherStoreResult->variant);

        // Different company -> NotFound
        $otherCompanyResult = $this->service->lookup('6281003333333', $this->store->id);
        $this->assertSame(BarcodeScanStatus::NotFound, $otherCompanyResult->status);
        $this->assertNull($otherCompanyResult->variant);

        // Unknown barcode -> NotFound
        $this->assertSame(
            BarcodeScanStatus::NotFound,
            $this->service->lookup('9999999999999', $this->store->id)->status
        );

        // Blank / control-only input -> NotFound with zero DB queries
        DB::flushQueryLog();
        DB::enableQueryLog();
        $blankResult = $this->service->lookup("  \r\n\t ", $this->store->id);
        $blankQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(BarcodeScanStatus::NotFound, $blankResult->status);
        $this->assertSame('', $blankResult->barcode);
        $this->assertSame(0, $blankQueryCount);

        // Partial prefix of existing barcode -> NotFound (exact match only)
        $this->assertSame(
            BarcodeScanStatus::NotFound,
            $this->service->lookup('6281001', $this->store->id)->status
        );
    }

    public function test_lookup_executes_bounded_queries_without_n_plus_one(): void
    {
        $barcodes = array_map(
            static fn (int $i): string => sprintf('62890000000%02d', $i),
            range(1, 10)
        );
        $this->createVariantWithBarcodes(barcodes: $barcodes);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $result = $this->service->lookup($barcodes[9], $this->store->id);

        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertTrue($result->isFound());
        $this->assertCount(10, $result->variant?->getAllBarcodesAsArray());
        $this->assertLessThanOrEqual(6, $queryCount, "Expected bounded eager-loaded queries, got {$queryCount}.");
    }

    public function test_belongs_to_company_global_scope_blocks_cross_tenant_store_id_for_authenticated_user(): void
    {
        $companyB = Company::factory()->create();
        $storeB = Store::factory()->create(['company_id' => $companyB->id]);
        $this->createVariantWithBarcodes(
            barcodes: ['6281009999991'],
            company: $companyB,
            store: $storeB,
        );

        $companyAUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $this->actingAs($companyAUser);

        // Even if a foreign store_id is passed directly, BelongsToCompany blocks it at SQL level
        $result = $this->service->lookup('6281009999991', $storeB->id);

        $this->assertSame(BarcodeScanStatus::NotFound, $result->status);
        $this->assertNull($result->variant);

        // Company-level user (store_id = null, so BelongsToStore is bypassed) is also isolated by BelongsToCompany
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
        ]);

        $this->actingAs($companyAdmin);

        $adminResult = $this->service->lookup('6281009999991', $storeB->id);

        $this->assertSame(BarcodeScanStatus::NotFound, $adminResult->status);
        $this->assertNull($adminResult->variant);
    }

    public function test_shared_barcode_across_stores_and_companies_resolves_per_store_without_collisions(): void
    {
        $storeB = Store::factory()->create(['company_id' => $this->company->id]);
        $companyB = Company::factory()->create();
        $storeC = Store::factory()->create(['company_id' => $companyB->id]);

        $sharedCode = '6281001234567';

        $variantA = $this->createVariantWithBarcodes(
            productOverrides: ['name_en' => 'Pepsi Store A'],
            variantOverrides: ['retail_price' => 10.00],
            barcodes: [$sharedCode],
        );
        $variantB = $this->createVariantWithBarcodes(
            productOverrides: ['name_en' => 'Pepsi Store B'],
            variantOverrides: ['retail_price' => 12.00],
            barcodes: [$sharedCode],
            store: $storeB,
        );
        $variantC = $this->createVariantWithBarcodes(
            productOverrides: ['name_en' => 'Pepsi Company B'],
            variantOverrides: ['retail_price' => 15.00],
            barcodes: [$sharedCode],
            company: $companyB,
            store: $storeC,
        );

        // Tenant IDs are populated automatically on ProductBarcode from parent variant
        $this->assertDatabaseHas('product_barcodes', [
            'product_variant_id' => $variantA->id,
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'barcode' => $sharedCode,
        ]);
        $this->assertDatabaseHas('product_barcodes', [
            'product_variant_id' => $variantB->id,
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
            'barcode' => $sharedCode,
        ]);
        $this->assertDatabaseHas('product_barcodes', [
            'product_variant_id' => $variantC->id,
            'company_id' => $companyB->id,
            'store_id' => $storeC->id,
            'barcode' => $sharedCode,
        ]);

        // Unauthenticated per-store lookup resolves each store's own variant
        $resA = $this->service->lookup($sharedCode, $this->store->id);
        $resB = $this->service->lookup($sharedCode, $storeB->id);
        $resC = $this->service->lookup($sharedCode, $storeC->id);

        $this->assertSame($variantA->id, $resA->variant?->id);
        $this->assertSame($variantB->id, $resB->variant?->id);
        $this->assertSame($variantC->id, $resC->variant?->id);

        // Duplicate barcode inside the SAME store is blocked by the composite unique constraint
        $secondVariantInStoreA = $this->createVariantWithBarcodes(
            productOverrides: ['name_en' => 'Cola Store A'],
            barcodes: [],
        );

        $this->expectException(UniqueConstraintViolationException::class);

        ProductBarcode::create([
            'product_variant_id' => $secondVariantInStoreA->id,
            'barcode' => $sharedCode,
        ]);
    }

    public function test_lookup_allows_zero_stock_when_require_stock_is_false_while_still_enforcing_active_and_store(): void
    {
        $zeroStockVariant = $this->createVariantWithBarcodes(
            variantOverrides: ['quantity' => 0.000],
            barcodes: ['6281009900001'],
        );
        $inactiveZeroStockVariant = $this->createVariantWithBarcodes(
            productOverrides: ['is_active' => false],
            variantOverrides: ['quantity' => 0.000],
            barcodes: ['6281009900002'],
        );

        $otherStore = Store::factory()->create(['company_id' => $this->company->id]);
        $this->createVariantWithBarcodes(
            variantOverrides: ['quantity' => 0.000],
            barcodes: ['6281009900003'],
            store: $otherStore,
        );

        // Default (requireStock: true) rejects 0-stock item
        $defaultResult = $this->service->lookup('6281009900001', $this->store->id);
        $this->assertSame(BarcodeScanStatus::OutOfStock, $defaultResult->status);

        // requireStock: false allows 0-stock active item in same store
        $purchaseResult = $this->service->lookup('6281009900001', $this->store->id, requireStock: false);
        $this->assertSame(BarcodeScanStatus::Found, $purchaseResult->status);
        $this->assertTrue($purchaseResult->isFound());
        $this->assertSame($zeroStockVariant->id, $purchaseResult->variant?->id);

        // Still rejects inactive product when requireActive stays true
        $inactiveResult = $this->service->lookup('6281009900002', $this->store->id, requireStock: false, requireActive: true);
        $this->assertSame(BarcodeScanStatus::Inactive, $inactiveResult->status);
        $this->assertSame($inactiveZeroStockVariant->id, $inactiveResult->variant?->id);

        // Still rejects foreign store barcode
        $wrongStoreResult = $this->service->lookup('6281009900003', $this->store->id, requireStock: false, requireActive: false);
        $this->assertSame(BarcodeScanStatus::NotFound, $wrongStoreResult->status);
    }

    public function test_lookup_allows_inactive_variants_when_require_active_is_false(): void
    {
        $inactiveProductVariant = $this->createVariantWithBarcodes(
            productOverrides: ['is_active' => false],
            variantOverrides: ['quantity' => 0.000, 'is_active' => true],
            barcodes: ['6281009900004'],
        );
        $inactiveVariant = $this->createVariantWithBarcodes(
            productOverrides: ['is_active' => true],
            variantOverrides: ['quantity' => 5.000, 'is_active' => false],
            barcodes: ['6281009900005'],
        );

        // With requireActive: false and requireStock: false (e.g. historical return forms), both resolve Found
        $resProductInactive = $this->service->lookup('  ٦٢٨١٠٠٩٩٠٠٠٠٤ ', $this->store->id, requireStock: false, requireActive: false);
        $this->assertSame(BarcodeScanStatus::Found, $resProductInactive->status);
        $this->assertSame($inactiveProductVariant->id, $resProductInactive->variant?->id);

        $resVariantInactive = $this->service->lookup('6281009900005', $this->store->id, requireStock: true, requireActive: false);
        $this->assertSame(BarcodeScanStatus::Found, $resVariantInactive->status);
        $this->assertSame($inactiveVariant->id, $resVariantInactive->variant?->id);
    }
}
