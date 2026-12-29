<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use Database\Seeders\DemoCompanySeeder;
use Database\Seeders\DemoDevelopmentDataSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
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
        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
        ]);

        $seeder = new DemoDevelopmentDataSeeder;

        $seeder->seedBarcodeEdgeCaseVariants($company, $store, $category, $uom, null);
        $seeder->seedBarcodeEdgeCaseVariants($company, $store, $category, $uom, null);

        $this->assertSame(2, Product::count());
        $this->assertSame(5, ProductVariant::count());
        $this->assertSame(5, ProductBarcode::count());
        $this->assertTrue(Product::query()->whereNotNull('tax_class_id')->doesntExist());

        foreach (['6280000000002', '6280000000000', '6280000000099', 'SKU-TEST-01', '6280000000098'] as $code) {
            $this->assertDatabaseHas('product_barcodes', [
                'company_id' => $company->id,
                'store_id' => $store->id,
                'barcode' => $code,
            ]);
        }
    }

    public function test_seed_barcode_edge_case_variants_rejects_null_uom_without_orphans(): void
    {
        $company = Company::factory()->create();
        $store = Store::factory()->create(['company_id' => $company->id]);
        $category = ProductCategory::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
        ]);

        $seeder = new DemoDevelopmentDataSeeder;

        try {
            $seeder->seedBarcodeEdgeCaseVariants($company, $store, $category, null);
            $this->fail('Expected TypeError when passing null UnitOfMeasure.');
        } catch (TypeError) {
            $this->assertSame(0, Product::count());
            $this->assertSame(0, ProductVariant::count());
        }
    }

    public function test_demo_seeders_create_no_tax_classes_and_seed_zero_tax_documents(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(DemoCompanySeeder::class);
        $this->seed(DemoDevelopmentDataSeeder::class);

        $this->assertSame(0, TaxClass::count());
        $this->assertGreaterThan(0, Product::count());
        $this->assertTrue(Product::query()->whereNotNull('tax_class_id')->doesntExist());

        $purchaseInvoices = PurchaseInvoice::all();
        $this->assertCount(4, $purchaseInvoices);
        foreach ($purchaseInvoices as $invoice) {
            $this->assertEquals(0.00, (float) $invoice->total_tax_amount);
            $this->assertEquals((float) $invoice->total_before_tax, (float) $invoice->total_amount);
        }

        $purchaseInvoiceItems = PurchaseInvoiceItem::all();
        $this->assertCount(4, $purchaseInvoiceItems);
        foreach ($purchaseInvoiceItems as $item) {
            $this->assertEquals(0.00, (float) $item->tax_rate);
            $this->assertEquals(0.00, (float) $item->tax_amount);
            $this->assertEquals((float) $item->subtotal, (float) $item->line_total);
        }

        $purchaseReturns = PurchaseReturn::all();
        $this->assertCount(4, $purchaseReturns);
        foreach ($purchaseReturns as $return) {
            $this->assertEquals(0.00, (float) $return->total_tax_amount);
            $this->assertEquals((float) $return->total_before_tax, (float) $return->total_amount);
        }

        $purchaseReturnItems = PurchaseReturnItem::all();
        $this->assertCount(4, $purchaseReturnItems);
        foreach ($purchaseReturnItems as $item) {
            $this->assertEquals(0.00, (float) $item->tax_rate);
            $this->assertEquals(0.00, (float) $item->tax_amount);
            $this->assertEquals((float) $item->subtotal, (float) $item->line_total);
        }
    }
}
