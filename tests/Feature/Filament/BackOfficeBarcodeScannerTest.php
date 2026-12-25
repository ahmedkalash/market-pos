<?php

namespace Tests\Feature\Filament;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\PaymentMethod;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\Roles;
use App\Enums\SaleInvoiceStatus;
use App\Filament\Resources\PurchaseInvoices\Pages\CreatePurchaseInvoice;
use App\Filament\Resources\PurchaseReturns\Pages\CreatePurchaseReturn;
use App\Filament\Resources\SaleInvoices\Pages\CreateSaleInvoice;
use App\Filament\Resources\SaleReturnInvoices\Pages\CreateSaleReturnInvoice;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceItem;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class BackOfficeBarcodeScannerTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $store;

    private Store $otherStore;

    private User $companyAdmin;

    private ProductCategory $category;

    private TaxClass $taxClass;

    private UnitOfMeasure $uom;

    private Vendor $vendor;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        $this->store = Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);
        $this->otherStore = Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);

        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->company->id);

        $this->companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->companyAdmin->assignRole(Roles::COMPANY_ADMIN->value);

        $this->category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $this->taxClass = TaxClass::factory()->create([
            'company_id' => $this->company->id,
            'rate' => 0,
        ]);
        $this->uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $this->vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Supplier One',
            'is_active' => true,
        ]);
        $this->customer = Customer::factory()->create([
            'company_id' => $this->company->id,
            'is_active' => true,
        ]);

        $this->actingAs($this->companyAdmin);
    }

    /**
     * @param  array<string, mixed>  $productOverrides
     * @param  array<string, mixed>  $variantOverrides
     */
    private function createVariantWithBarcode(
        string $barcode,
        array $productOverrides = [],
        array $variantOverrides = [],
        ?Store $store = null,
    ): ProductVariant {
        $targetStore = $store ?? $this->store;

        $category = $targetStore->id === $this->store->id
            ? $this->category
            : ProductCategory::factory()->create([
                'company_id' => $this->company->id,
                'store_id' => $targetStore->id,
            ]);

        $uom = $targetStore->id === $this->store->id
            ? $this->uom
            : UnitOfMeasure::factory()->create([
                'company_id' => $this->company->id,
                'store_id' => $targetStore->id,
            ]);

        $product = Product::factory()->create(array_merge([
            'company_id' => $this->company->id,
            'store_id' => $targetStore->id,
            'category_id' => $category->id,
            'tax_class_id' => $this->taxClass->id,
            'name_en' => 'Almarai Fresh Milk',
            'name_ar' => 'حليب المراعي طازج',
            'is_active' => true,
        ], $productOverrides));

        $variant = ProductVariant::factory()->create(array_merge([
            'company_id' => $this->company->id,
            'store_id' => $targetStore->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'name_en' => '1 Liter',
            'name_ar' => '1 لتر',
            'retail_price' => 30.00,
            'purchase_price' => 20.00,
            'quantity' => 15.000,
            'is_active' => true,
        ], $variantOverrides));

        ProductBarcode::create([
            'product_variant_id' => $variant->id,
            'barcode' => $barcode,
        ]);

        return $variant->fresh(['product', 'barcodes']);
    }

    public function test_sale_invoice_scanner_normalizes_input_and_enforces_store_active_and_stock(): void
    {
        $activeVariant = $this->createVariantWithBarcode('6281001111111');
        $zeroStockVariant = $this->createVariantWithBarcode(
            '6281001111112',
            ['name_en' => 'Zero Stock Milk'],
            ['quantity' => 0.000],
        );
        $inactiveVariant = $this->createVariantWithBarcode(
            '6281001111113',
            ['name_en' => 'Inactive Juice', 'is_active' => false],
        );
        $this->createVariantWithBarcode(
            '6281001111114',
            ['name_en' => 'Other Store Soda'],
            store: $this->otherStore,
        );

        // Company-level admin scanning before choosing store_id sees select_store_first warning
        Livewire::test(CreateSaleInvoice::class)
            ->fillForm([
                'store_id' => null,
                'barcode_scanner' => '6281001111111',
            ])
            ->assertNotified(__('app.select_store_first'))
            ->assertFormSet(['barcode_scanner' => null]);

        // Zero-stock item is blocked on SaleInvoiceForm (requireStock: true, matching POS)
        Livewire::test(CreateSaleInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'barcode_scanner' => '6281001111112',
            ])
            ->assertNotified(__('app.product_out_of_stock', ['name' => $zeroStockVariant->full_qualified_name]))
            ->assertSet('data.items', []);

        // Inactive item is blocked
        Livewire::test(CreateSaleInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'barcode_scanner' => '6281001111113',
            ])
            ->assertNotified(__('app.product_inactive', ['name' => $inactiveVariant->full_qualified_name]))
            ->assertSet('data.items', []);

        // Other-store barcode returns product_not_found
        Livewire::test(CreateSaleInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'barcode_scanner' => '6281001111114',
            ])
            ->assertNotified(__('app.product_not_found'))
            ->assertSet('data.items', []);

        // Arabic-Indic digits + control chars + whitespace normalize cleanly and add the variant
        $component = Livewire::test(CreateSaleInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'barcode_scanner' => "  ٦٢٨١٠٠١١١١١١١\r\n\t",
            ])
            ->assertNotified(__('sale_invoice.item_added'))
            ->assertFormSet(['barcode_scanner' => null]);

        $items = array_values($component->get('data.items'));
        $this->assertCount(1, $items);
        $this->assertSame($activeVariant->id, (int) $items[0]['product_variant_id']);
    }

    public function test_purchase_invoice_scanner_allows_zero_stock_and_blocks_inactive_and_missing_store(): void
    {
        $zeroStockVariant = $this->createVariantWithBarcode(
            '6281002222221',
            ['name_en' => 'Restock Rice'],
            ['quantity' => 0.000],
        );
        $inactiveVariant = $this->createVariantWithBarcode(
            '6281002222222',
            ['name_en' => 'Discontinued Tea', 'is_active' => false],
            ['quantity' => 0.000],
        );

        // Missing store_id warns before querying
        Livewire::test(CreatePurchaseInvoice::class)
            ->fillForm([
                'store_id' => null,
                'barcode_scanner' => '6281002222221',
            ])
            ->assertNotified(__('app.select_store_first'))
            ->assertSet('data.items', []);

        // Inactive item is blocked
        Livewire::test(CreatePurchaseInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'barcode_scanner' => '6281002222222',
            ])
            ->assertNotified(__('app.product_inactive', ['name' => $inactiveVariant->full_qualified_name]))
            ->assertSet('data.items', []);

        // Zero-stock item with Arabic-Indic digits is allowed and added for restocking
        $component = Livewire::test(CreatePurchaseInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'barcode_scanner' => '  ٦٢٨١٠٠٢٢٢٢٢٢١ ',
            ])
            ->assertNotified(__('purchase_invoice.item_added'))
            ->assertFormSet(['barcode_scanner' => null]);

        $items = array_values($component->get('data.items'));
        $this->assertCount(1, $items);
        $this->assertSame($zeroStockVariant->id, (int) $items[0]['product_variant_id']);
    }

    public function test_sale_return_scanner_supports_zero_stock_and_inactive_items_and_keeps_product_search_name_only(): void
    {
        $returnedVariant = $this->createVariantWithBarcode(
            '6281003333331',
            ['name_en' => 'Almarai Yogurt', 'is_active' => false],
            ['quantity' => 0.000, 'is_active' => false],
        );
        $unrelatedStoreVariant = $this->createVariantWithBarcode(
            '6281003333332',
            ['name_en' => 'Unrelated Water'],
        );

        $saleInvoice = SaleInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $this->customer->id,
            'user_id' => $this->companyAdmin->id,
            'invoice_number' => 'INV-TEST-RET-1',
            'status' => SaleInvoiceStatus::Finalized,
            'payment_method' => PaymentMethod::Cash,
            'subtotal' => 90.00,
            'total_amount' => 90.00,
        ]);

        SaleInvoiceItem::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'sale_invoice_id' => $saleInvoice->id,
            'product_variant_id' => $returnedVariant->id,
            'quantity' => 3.000,
            'returned_quantity' => 0.000,
            'unit_price' => 30.00,
            'purchase_price' => 20.00,
            'subtotal' => 90.00,
            'line_total' => 90.00,
        ]);

        // Unrelated product in the same store warns product_not_in_invoice
        Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm([
                'invoice_number_input' => $saleInvoice->invoice_number,
                'barcode_scanner' => $unrelatedStoreVariant->barcodes->first()->barcode,
            ])
            ->assertNotified(__('sale_return.product_not_in_invoice'))
            ->assertSet('data.items', []);

        // Scanning returnedVariant (now 0-stock & inactive) with Arabic digits adds it and shows success notification
        $component = Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm([
                'invoice_number_input' => $saleInvoice->invoice_number,
                'barcode_scanner' => "  ٦٢٨١٠٠٣٣٣٣٣٣١\n",
            ])
            ->assertNotified(__('app.item_added'))
            ->assertFormSet(['barcode_scanner' => null]);

        $items = array_values($component->get('data.items'));
        $this->assertCount(1, $items);
        $this->assertSame($returnedVariant->id, (int) $items[0]['product_variant_id']);

        // product_search is strictly name-only: name search returns results, barcode search returns []
        /** @var Select $productSearch */
        $productSearch = $component->instance()->form->getComponent('product_search');
        $this->assertInstanceOf(Select::class, $productSearch);

        $nameResults = $productSearch->getSearchResults('Yogurt');
        $this->assertCount(1, $nameResults);

        $barcodeResults = $productSearch->getSearchResults('6281003333331');
        $this->assertSame([], $barcodeResults);
    }

    public function test_purchase_return_scanner_supports_inactive_items_and_enforces_physical_stock_and_name_only_search(): void
    {
        $returnedVariant = $this->createVariantWithBarcode(
            '6281004444441',
            ['name_en' => 'Damaged Olive Oil', 'is_active' => false],
            ['quantity' => 5.000, 'is_active' => false],
        );
        $zeroStockOnInvoiceVariant = $this->createVariantWithBarcode(
            '6281004444443',
            ['name_en' => 'Sold Out Vinegar'],
            ['quantity' => 0.000],
        );
        $unrelatedStoreVariant = $this->createVariantWithBarcode(
            '6281004444442',
            ['name_en' => 'Unrelated Sugar'],
        );

        $purchaseInvoice = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'user_id' => $this->companyAdmin->id,
            'invoice_number' => 'PINV-TEST-RET-1',
            'status' => PurchaseInvoiceStatus::Finalized,
            'received_at' => now()->toDateString(),
            'subtotal' => 80.00,
            'total_amount' => 80.00,
        ]);

        PurchaseInvoiceItem::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'purchase_invoice_id' => $purchaseInvoice->id,
            'product_variant_id' => $returnedVariant->id,
            'quantity' => 2.000,
            'returned_quantity' => 0.000,
            'unit_cost' => 20.00,
            'subtotal' => 40.00,
            'line_total' => 40.00,
        ]);

        PurchaseInvoiceItem::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'purchase_invoice_id' => $purchaseInvoice->id,
            'product_variant_id' => $zeroStockOnInvoiceVariant->id,
            'quantity' => 2.000,
            'returned_quantity' => 0.000,
            'unit_cost' => 20.00,
            'subtotal' => 40.00,
            'line_total' => 40.00,
        ]);

        // Unrelated product in the same store warns product_not_in_invoice
        Livewire::test(CreatePurchaseReturn::class)
            ->fillForm([
                'invoice_number_input' => $purchaseInvoice->invoice_number,
                'barcode_scanner' => $unrelatedStoreVariant->barcodes->first()->barcode,
            ])
            ->assertNotified(__('purchase_return.product_not_in_invoice'))
            ->assertSet('data.items', []);

        // Item on invoice with 0 physical stock cannot be returned to vendor -> warns no_remaining_quantity
        Livewire::test(CreatePurchaseReturn::class)
            ->fillForm([
                'invoice_number_input' => $purchaseInvoice->invoice_number,
                'barcode_scanner' => '6281004444443',
            ])
            ->assertNotified(__('purchase_return.no_remaining_quantity'))
            ->assertSet('data.items', []);

        // Scanning returnedVariant (now inactive, with 5 physical stock) with Arabic digits adds it and shows success notification
        $component = Livewire::test(CreatePurchaseReturn::class)
            ->fillForm([
                'invoice_number_input' => $purchaseInvoice->invoice_number,
                'barcode_scanner' => '  ٦٢٨١٠٠٤٤٤٤٤٤١ ',
            ])
            ->assertNotified(__('app.item_added'))
            ->assertFormSet(['barcode_scanner' => null]);

        $items = array_values($component->get('data.items'));
        $this->assertCount(1, $items);
        $this->assertSame($returnedVariant->id, (int) $items[0]['product_variant_id']);

        // product_search is strictly name-only: name search returns results, barcode search returns []
        /** @var Select $productSearch */
        $productSearch = $component->instance()->form->getComponent('product_search');
        $this->assertInstanceOf(Select::class, $productSearch);

        $nameResults = $productSearch->getSearchResults('Olive Oil');
        $this->assertCount(1, $nameResults);

        $barcodeResults = $productSearch->getSearchResults('6281004444441');
        $this->assertSame([], $barcodeResults);
    }

    public function test_sale_and_purchase_product_search_eager_loads_barcodes_without_n_plus_one(): void
    {
        $this->createVariantWithBarcode('6281005555551', ['name_en' => 'Searchable Alpha One']);
        $this->createVariantWithBarcode('6281005555552', ['name_en' => 'Searchable Alpha Two']);
        $this->createVariantWithBarcode('6281005555553', ['name_en' => 'Searchable Alpha Three']);

        $saleComponent = Livewire::test(CreateSaleInvoice::class)
            ->fillForm(['store_id' => $this->store->id]);

        /** @var Select $saleProductSearch */
        $saleProductSearch = $saleComponent->instance()->form->getComponent('product_search');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $saleResults = $saleProductSearch->getSearchResults('Searchable Alpha');
        $saleBarcodeQueries = collect(DB::getQueryLog())
            ->filter(static fn (array $entry): bool => str_contains($entry['query'], 'product_barcodes'))
            ->count();
        DB::disableQueryLog();

        $this->assertCount(3, $saleResults);
        $this->assertSame(1, $saleBarcodeQueries);
        $this->assertSame([], $saleProductSearch->getSearchResults('6281005555551'));

        $purchaseComponent = Livewire::test(CreatePurchaseInvoice::class)
            ->fillForm(['store_id' => $this->store->id]);

        /** @var Select $purchaseProductSearch */
        $purchaseProductSearch = $purchaseComponent->instance()->form->getComponent('product_search');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $purchaseResults = $purchaseProductSearch->getSearchResults('Searchable Alpha');
        $purchaseBarcodeQueries = collect(DB::getQueryLog())
            ->filter(static fn (array $entry): bool => str_contains($entry['query'], 'product_barcodes'))
            ->count();
        DB::disableQueryLog();

        $this->assertCount(3, $purchaseResults);
        $this->assertSame(1, $purchaseBarcodeQueries);
        $this->assertSame([], $purchaseProductSearch->getSearchResults('6281005555551'));
    }
}
