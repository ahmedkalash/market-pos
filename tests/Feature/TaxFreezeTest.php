<?php

namespace Tests\Feature;

use App\DTOs\Checkout\CartItemDTO;
use App\DTOs\Checkout\CheckoutMetaDataDTO;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseReturnStatus;
use App\Enums\Roles;
use App\Enums\SaleInvoiceStatus;
use App\Filament\Pages\Auth\RegisterCompany;
use App\Filament\Pages\CompanySettingsPage;
use App\Filament\Pages\PosTerminal;
use App\Filament\Pages\StoreSettingsPage;
use App\Filament\Resources\Customers\Pages\ManageCustomers;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Filament\Resources\Vendors\Pages\ListVendors;
use App\Models\Company;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceItem;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Vendor;
use App\Services\OtpService;
use App\Services\PosCheckoutService;
use App\Services\PurchaseInvoiceService;
use App\Services\SaleInvoiceService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TaxFreezeTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $store;

    private User $companyAdmin;

    private User $storeManager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        $this->store = Store::factory()->create([
            'company_id' => $this->company->id,
            'pos_require_open_shift' => false,
            'back_office_require_open_shift' => false,
        ]);

        setPermissionsTeamId($this->company->id);

        $adminRole = Role::firstOrCreate([
            'name' => Roles::COMPANY_ADMIN->value,
            'company_id' => $this->company->id,
            'guard_name' => 'web',
        ]);
        $adminRole->syncPermissions([
            'update_setting',
            'view_any_store',
            'view_store',
            'update_store',
            'view_any_product',
            'view_product',
            'create_product',
            'update_product',
            'view_any_vendor',
            'create_vendor',
            'view_any_customer',
            'create_customer',
            'access_pos',
        ]);

        $this->companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->companyAdmin->assignRole($adminRole);

        $managerRole = Role::firstOrCreate([
            'name' => Roles::STORE_MANAGER->value,
            'company_id' => $this->company->id,
            'guard_name' => 'web',
        ]);
        $managerRole->syncPermissions([
            'manage_store_settings',
            'access_pos',
            'view_any_product',
            'view_product',
            'create_product',
            'update_product',
        ]);

        $this->storeManager = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->storeManager->assignRole($managerRole);
    }

    public function test_product_form_and_table_hide_tax_class_and_create_product_with_null_tax_class(): void
    {
        config()->set('app.bilingual_enabled', true);
        $category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $this->actingAs($this->companyAdmin);

        $listComponent = Livewire::test(ListProducts::class)
            ->assertTableColumnDoesNotExist(lang_suffix('taxClass.name'))
            ->callAction('create', data: [
                'store_id' => $this->store->id,
                'category_id' => $category->id,
                'name_ar' => 'منتج بدون ضريبة',
                'name_en' => 'Tax Free Product',
                'description_ar' => 'وصف',
                'description_en' => 'Description',
            ])
            ->assertHasNoActionErrors();

        $this->assertNull($listComponent->instance()->getTable()->getFilter('tax_class_id'));

        $product = Product::query()->where('name_en', 'Tax Free Product')->firstOrFail();
        $this->assertNull($product->tax_class_id);

        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertSchemaComponentDoesNotExist('tax_class_id')
            ->fillForm([
                'name_en' => 'Updated Tax Free Product',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $product->refresh();
        $this->assertSame('Updated Tax Free Product', $product->name_en);
        $this->assertNull($product->tax_class_id);
    }

    public function test_deleting_tax_class_sets_product_tax_class_id_to_null(): void
    {
        $taxClass = TaxClass::factory()->create([
            'company_id' => $this->company->id,
            'rate' => 14.00,
        ]);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'tax_class_id' => $taxClass->id,
        ]);

        $taxClass->delete();

        $product->refresh();
        $this->assertNull($product->tax_class_id);
    }

    public function test_company_settings_page_hides_taxation_fields_and_saves_cleanly(): void
    {
        $this->actingAs($this->companyAdmin);

        Livewire::test(CompanySettingsPage::class)
            ->assertSchemaComponentDoesNotExist('tax_label')
            ->assertSchemaComponentDoesNotExist('vat_number')
            ->assertSchemaComponentDoesNotExist('tax_is_inclusive')
            ->assertSchemaComponentDoesNotExist('taxClasses')
            ->assertSchemaComponentDoesNotExist('receipt_show_vat_number')
            ->fillForm([
                'phone' => '01000000099',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('01000000099', $this->company->fresh()->phone);
    }

    public function test_store_settings_and_edit_store_hide_receipt_show_vat_number(): void
    {
        $this->actingAs($this->storeManager);

        Livewire::test(StoreSettingsPage::class)
            ->assertSchemaComponentDoesNotExist('receipt_show_vat_number');

        $this->actingAs($this->companyAdmin);

        Livewire::test(EditStore::class, ['record' => $this->store->getRouteKey()])
            ->assertSchemaComponentDoesNotExist('receipt_show_vat_number');
    }

    public function test_register_company_does_not_seed_tax_classes(): void
    {
        config()->set('app.bilingual_enabled', true);
        Plan::factory()->create(['slug' => 'trial']);

        $otpMock = Mockery::mock(OtpService::class);
        $otpMock->shouldReceive('verify')
            ->once()
            ->with('new-owner@example.com', '123456')
            ->andReturnTrue();
        $this->app->instance(OtpService::class, $otpMock);

        Livewire::test(RegisterCompany::class)
            ->fillForm([
                'company_name_ar' => 'شركة اختبار',
                'company_name_en' => 'Test Freeze Co',
                'company_phone' => '01012345678',
                'name' => 'Test Owner',
                'email' => 'new-owner@example.com',
                'password' => 'Password123!',
                'passwordConfirmation' => 'Password123!',
                'otp_code' => '123456',
            ])
            ->call('register')
            ->assertHasNoFormErrors();

        $registeredCompany = Company::query()->where('name_en', 'Test Freeze Co')->first();
        $this->assertNotNull($registeredCompany);
        $this->assertDatabaseHas('users', [
            'company_id' => $registeredCompany->id,
            'email' => 'new-owner@example.com',
        ]);
        $this->assertSame(0, TaxClass::query()->withoutGlobalScopes()->where('company_id', $registeredCompany->id)->count());
    }

    public function test_sale_purchase_and_pos_services_calculate_zero_tax_for_products_with_null_tax_class(): void
    {
        $this->actingAs($this->storeManager);

        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'tax_class_id' => null,
        ]);

        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 100.00,
            'min_retail_price' => 100.00,
            'purchase_price' => 60.00,
            'quantity' => 50,
            'is_active' => true,
        ]);

        $saleInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
            'shipping_cost' => 0,
        ]);
        $saleItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $saleInvoice->id,
            'product_variant_id' => $variant->id,
            'price_type' => PriceType::Retail,
            'quantity' => 2,
            'unit_price' => 100.00,
            'tax_rate' => 14.00,
            'tax_amount' => 28.00,
        ]);

        SaleInvoiceService::make()->recalculateTotals($saleInvoice);

        $saleInvoice->refresh();
        $saleItem->refresh();
        $this->assertEquals(0.00, (float) $saleItem->tax_rate);
        $this->assertEquals(0.00, (float) $saleItem->tax_amount);
        $this->assertEquals(200.00, (float) $saleItem->line_total);
        $this->assertEquals(200.00, (float) $saleInvoice->total_before_tax);
        $this->assertEquals(0.00, (float) $saleInvoice->total_tax_amount);
        $this->assertEquals(200.00, (float) $saleInvoice->total_amount);

        $vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Test Vendor',
            'is_active' => true,
        ]);
        $purchaseInvoice = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $vendor->id,
            'invoice_number' => 'PI-TAX-FREE-001',
            'status' => PurchaseInvoiceStatus::Draft,
            'received_at' => now(),
        ]);
        $purchaseItem = PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $purchaseInvoice->id,
            'product_variant_id' => $variant->id,
            'quantity' => 3,
            'unit_cost' => 60.00,
            'subtotal' => 180.00,
            'tax_rate' => 14.00,
            'tax_amount' => 25.20,
            'line_total' => 205.20,
        ]);

        PurchaseInvoiceService::make()->recalculateTotals($purchaseInvoice);

        $purchaseInvoice->refresh();
        $purchaseItem->refresh();
        $this->assertEquals(0.00, (float) $purchaseItem->tax_rate);
        $this->assertEquals(0.00, (float) $purchaseItem->tax_amount);
        $this->assertEquals(180.00, (float) $purchaseItem->line_total);
        $this->assertEquals(180.00, (float) $purchaseInvoice->total_before_tax);
        $this->assertEquals(0.00, (float) $purchaseInvoice->total_tax_amount);
        $this->assertEquals(180.00, (float) $purchaseInvoice->total_amount);

        $purchaseReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $vendor->id,
            'original_invoice_id' => $purchaseInvoice->id,
            'return_number' => 'PR-TAX-FREE-001',
            'return_reason' => 'Test return',
            'status' => PurchaseReturnStatus::Draft,
            'returned_at' => now(),
        ]);
        $purchaseReturnItem = PurchaseReturnItem::create([
            'purchase_return_id' => $purchaseReturn->id,
            'original_item_id' => $purchaseItem->id,
            'product_variant_id' => $variant->id,
            'quantity' => 1,
            'unit_cost' => 60.00,
            'effective_unit_refund' => 60.00,
            'subtotal' => 60.00,
            'tax_rate' => 14.00,
            'tax_amount' => 8.40,
            'line_total' => 68.40,
        ]);

        PurchaseInvoiceService::make()->recalculateReturnTotals($purchaseReturn);

        $purchaseReturn->refresh();
        $purchaseReturnItem->refresh();
        $this->assertEquals(0.00, (float) $purchaseReturnItem->tax_rate);
        $this->assertEquals(0.00, (float) $purchaseReturnItem->tax_amount);
        $this->assertEquals(60.00, (float) $purchaseReturnItem->line_total);
        $this->assertEquals(60.00, (float) $purchaseReturn->total_before_tax);
        $this->assertEquals(0.00, (float) $purchaseReturn->total_tax_amount);
        $this->assertEquals(60.00, (float) $purchaseReturn->total_amount);

        $posInvoice = PosCheckoutService::make()->checkout(
            cartData: [
                new CartItemDTO(
                    variantId: $variant->id,
                    quantity: 2,
                    priceType: PriceType::Retail,
                    unitPrice: 100.00,
                ),
            ],
            metaData: new CheckoutMetaDataDTO(
                storeId: $this->store->id,
                companyId: $this->company->id,
                paymentMethod: PaymentMethod::Cash,
            ),
            userId: $this->storeManager->id,
        );

        $posInvoice->load('items');
        $this->assertEquals(SaleInvoiceStatus::Finalized, $posInvoice->status);
        $this->assertEquals(0.00, (float) $posInvoice->total_tax_amount);
        $this->assertEquals(200.00, (float) $posInvoice->total_before_tax);
        $this->assertEquals(200.00, (float) $posInvoice->total_amount);
        $this->assertEquals(0.00, (float) $posInvoice->items->first()->tax_rate);
        $this->assertEquals(0.00, (float) $posInvoice->items->first()->tax_amount);
    }

    public function test_pos_terminal_does_not_render_tax_included_badge(): void
    {
        $this->actingAs($this->storeManager);

        Livewire::test(PosTerminal::class)
            ->assertDontSee(__('pos.tax_included'));
    }

    public function test_vendor_and_customer_forms_retain_optional_tax_number_field(): void
    {
        $this->actingAs($this->companyAdmin);

        Livewire::test(ListVendors::class)
            ->mountAction('create')
            ->assertSchemaComponentExists('tax_number');

        Livewire::test(ManageCustomers::class)
            ->mountAction('create')
            ->assertSchemaComponentExists('tax_number');
    }

    public function test_factories_default_to_zero_tax_and_null_tax_class(): void
    {
        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $this->assertNull($product->tax_class_id);
        $this->assertSame(0, TaxClass::count());

        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
        ]);
        $saleInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $item = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $saleInvoice->id,
            'product_variant_id' => $variant->id,
        ]);

        $this->assertEquals(0.00, (float) $item->tax_rate);
        $this->assertEquals(0.00, (float) $item->tax_amount);
        $this->assertEquals((float) $item->subtotal, (float) $item->line_total);
    }
}
