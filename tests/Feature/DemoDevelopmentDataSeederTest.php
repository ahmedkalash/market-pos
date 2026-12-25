<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use Database\Seeders\DemoDevelopmentDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use TypeError;

class DemoDevelopmentDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seed_barcode_edge_case_variants_is_idempotent_with_optional_null_brand(): void
    {
        $company = Company::factory()->create();
        $store = Store::factory()->create(['company_id' => $company->id]);
        $category = ProductCategory::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
        ]);
        $taxClass = TaxClass::factory()->create(['company_id' => $company->id]);
        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
        ]);

        $seeder = new DemoDevelopmentDataSeeder;

        $seeder->seedBarcodeEdgeCaseVariants($company, $store, $category, $taxClass, $uom, null);
        $seeder->seedBarcodeEdgeCaseVariants($company, $store, $category, $taxClass, $uom, null);

        $this->assertSame(2, Product::count());
        $this->assertSame(5, ProductVariant::count());
        $this->assertSame(5, ProductBarcode::count());

        foreach (['6280000000002', '6280000000000', '6280000000099', 'SKU-TEST-01', '6280000000098'] as $code) {
            $this->assertDatabaseHas('product_barcodes', [
                'company_id' => $company->id,
                'store_id' => $store->id,
                'barcode' => $code,
            ]);
        }
    }

    public function test_seed_barcode_edge_case_variants_rejects_null_uom_and_null_tax_class_without_orphans(): void
    {
        $company = Company::factory()->create();
        $store = Store::factory()->create(['company_id' => $company->id]);
        $category = ProductCategory::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
        ]);
        $taxClass = TaxClass::factory()->create(['company_id' => $company->id]);
        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
        ]);

        $seeder = new DemoDevelopmentDataSeeder;

        try {
            $seeder->seedBarcodeEdgeCaseVariants($company, $store, $category, $taxClass, null);
            $this->fail('Expected TypeError when passing null UnitOfMeasure.');
        } catch (TypeError) {
            $this->assertSame(0, Product::count());
            $this->assertSame(0, ProductVariant::count());
        }

        try {
            $seeder->seedBarcodeEdgeCaseVariants($company, $store, $category, null, $uom);
            $this->fail('Expected TypeError when passing null TaxClass.');
        } catch (TypeError) {
            $this->assertSame(0, Product::count());
            $this->assertSame(0, ProductVariant::count());
        }
    }
}
