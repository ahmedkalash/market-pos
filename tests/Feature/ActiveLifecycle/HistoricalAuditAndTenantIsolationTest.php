<?php

namespace Tests\Feature\ActiveLifecycle;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\InvoiceType;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseReturnStatus;
use App\Enums\Roles;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SaleReturnStatus;
use App\Filament\Helpers\ReturnInactiveItemHelper;
use App\Filament\Pages\PosTerminal;
use App\Filament\Resources\CashShifts\Pages\ListCashShifts;
use App\Filament\Resources\InventoryMovements\Pages\ManageInventoryMovements;
use App\Filament\Resources\PurchaseInvoices\Pages\ListPurchaseInvoices;
use App\Filament\Resources\PurchaseInvoices\Pages\ViewPurchaseInvoice;
use App\Filament\Resources\PurchaseReturns\Pages\CreatePurchaseReturn;
use App\Filament\Resources\PurchaseReturns\Pages\ListPurchaseReturns;
use App\Filament\Resources\PurchaseReturns\Pages\ViewPurchaseReturn;
use App\Filament\Resources\PurchaseReturns\Schemas\PurchaseReturnForm;
use App\Filament\Resources\SaleInvoices\Pages\ListSaleInvoices;
use App\Filament\Resources\SaleInvoices\Pages\ViewSaleInvoice;
use App\Filament\Resources\SaleReturnInvoices\Pages\CreateSaleReturnInvoice;
use App\Filament\Resources\SaleReturnInvoices\Pages\ListSaleReturnInvoices;
use App\Filament\Resources\SaleReturnInvoices\Pages\ViewSaleReturnInvoice;
use App\Filament\Resources\SaleReturnInvoices\Schemas\SaleReturnInvoiceForm;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceItem;
use App\Models\SaleReturnInvoice;
use App\Models\SaleReturnInvoiceItem;
use App\Models\Store;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Vendor;
use App\Services\PurchaseInvoiceService;
use App\Services\SaleInvoiceService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\HtmlString;
use Livewire\Livewire;
use Tests\TestCase;

class HistoricalAuditAndTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;

    private Company $companyB;

    private Store $storeA1;

    private Store $storeA2;

    private Store $storeB1;

    private User $adminA;

    private User $cashierA;

    private User $adminB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->companyA = Company::factory()->create(['is_active' => true, 'name_en' => 'Alpha Retail', 'name_ar' => 'ألفا']);
        $this->companyB = Company::factory()->create(['is_active' => true, 'name_en' => 'Beta Retail', 'name_ar' => 'بيتا']);

        app(CreateDefaultCompanyRolesAction::class)->execute($this->companyA);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->companyB);

        $this->storeA1 = Store::factory()->create(['company_id' => $this->companyA->id, 'is_active' => true]);
        $this->storeA2 = Store::factory()->create(['company_id' => $this->companyA->id, 'is_active' => true]);
        $this->storeB1 = Store::factory()->create(['company_id' => $this->companyB->id, 'is_active' => true]);

        setPermissionsTeamId($this->companyA->id);
        $this->adminA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'store_id' => null,
            'name' => 'Alpha Admin',
            'is_active' => true,
        ]);
        $this->adminA->assignRole(Roles::COMPANY_ADMIN->value);

        $this->cashierA = User::factory()->create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'name' => 'Alpha Former Cashier',
            'is_active' => true,
        ]);
        $this->cashierA->assignRole(Roles::CASHIER->value);

        setPermissionsTeamId($this->companyB->id);
        $this->adminB = User::factory()->create([
            'company_id' => $this->companyB->id,
            'store_id' => null,
            'name' => 'Beta Secret Admin',
            'is_active' => true,
        ]);
        $this->adminB->assignRole(Roles::COMPANY_ADMIN->value);

        setPermissionsTeamId($this->companyA->id);
    }

    public function test_all_six_tables_and_nine_audit_user_select_filters_isolate_tenants_while_keeping_deactivated_same_company_users(): void
    {
        // Deactivate Alpha cashier so we prove deactivated same-company users STILL appear in audit filters
        $this->cashierA->update(['is_active' => false]);

        $storeManagerA2 = User::factory()->create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA2->id,
            'name' => 'Alpha Store A2 Manager',
            'is_active' => true,
        ]);
        $storeManagerA2->assignRole(Roles::STORE_MANAGER->value);

        $this->actingAs($this->adminA);
        setPermissionsTeamId($this->companyA->id);

        $tableFiltersMap = [
            ListSaleInvoices::class => ['created_by', 'finalized_by'],
            ListSaleReturnInvoices::class => ['created_by', 'finalized_by'],
            ListPurchaseInvoices::class => ['created_by', 'finalized_by'],
            ListPurchaseReturns::class => ['created_by', 'finalized_by'],
            ListCashShifts::class => ['user_id'],
            ManageInventoryMovements::class => ['user_id'],
        ];

        $totalFiltersChecked = 0;

        foreach ($tableFiltersMap as $pageClass => $filterNames) {
            $component = Livewire::test($pageClass);
            $table = $component->instance()->getTable();
            $filterFields = $component->instance()->getTableFiltersForm()->getFlatFields(withHidden: true);

            foreach ($filterNames as $filterName) {
                $totalFiltersChecked++;
                $filter = $table->getFilter($filterName);
                $this->assertInstanceOf(SelectFilter::class, $filter, "{$pageClass} missing SelectFilter [{$filterName}].");

                $selectField = $filterFields["{$filterName}.values"] ?? $filterFields["{$filterName}.value"] ?? null;
                $this->assertNotNull($selectField, "{$pageClass} filter form field missing for [{$filterName}].");

                $options = ($selectField->isSearchable() && ! $selectField->isPreloaded())
                    ? $selectField->getSearchResults('')
                    : $selectField->getOptions();

                // Company B user MUST NEVER leak into Company A filters (neither preloaded nor via direct search)
                $this->assertArrayNotHasKey($this->adminB->id, $options, "Cross-tenant leak in {$pageClass}::{$filterName}!");
                $this->assertNotContains($this->adminB->name, $options, "Cross-tenant user name leaked in {$pageClass}::{$filterName}!");

                if ($selectField->isSearchable()) {
                    $betaSearch = $selectField->getSearchResults('Beta');
                    $this->assertArrayNotHasKey($this->adminB->id, $betaSearch, "Cross-tenant search leak in {$pageClass}::{$filterName}!");
                }

                // Same-company active admin, deactivated cashier, and sibling-store user MUST remain visible
                $this->assertArrayHasKey($this->adminA->id, $options, "Same-company admin missing in {$pageClass}::{$filterName}.");
                $this->assertArrayHasKey($this->cashierA->id, $options, "Deactivated same-company user missing in {$pageClass}::{$filterName}.");
                $this->assertArrayHasKey($storeManagerA2->id, $options, "Sibling-store user missing in {$pageClass}::{$filterName}.");
            }
        }

        $this->assertSame(10, $totalFiltersChecked);

        // Store-level user also sees same-company Company Admin & deactivated cashier, NEVER Company B
        $this->actingAs($storeManagerA2);
        $managerSaleList = Livewire::test(ListSaleInvoices::class);
        $managerFields = $managerSaleList->instance()->getTableFiltersForm()->getFlatFields(withHidden: true);
        $createdBySelect = $managerFields['created_by.values'] ?? $managerFields['created_by.value'];
        $createdByOptions = $createdBySelect->getOptions();
        $this->assertArrayNotHasKey($this->adminB->id, $createdByOptions);
        $this->assertArrayHasKey($this->adminA->id, $createdByOptions);
        $this->assertArrayHasKey($this->cashierA->id, $createdByOptions);
    }

    public function test_deactivated_user_and_company_admin_remain_visible_on_historical_tables_views_and_receipts(): void
    {
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->companyA->id, 'store_id' => $this->storeA1->id]);
        $product = Product::factory()->create(['company_id' => $this->companyA->id, 'store_id' => $this->storeA1->id, 'is_active' => true]);
        $variant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 50,
            'is_active' => true,
        ]);
        $customer = Customer::factory()->create(['company_id' => $this->companyA->id, 'name' => 'Archived VIP', 'is_active' => true]);

        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'customer_id' => $customer->id,
            'status' => SaleInvoiceStatus::Finalized,
            'payment_method' => PaymentMethod::Cash,
            'total_amount' => 100,
            'created_by' => $this->cashierA->id,
            'finalized_by' => $this->adminA->id,
            'finalized_at' => now(),
        ]);
        SaleInvoiceItem::create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $variant->id,
            'price_type' => PriceType::Retail,
            'quantity' => 2,
            'unit_price' => 50,
            'subtotal' => 100,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 100,
        ]);

        // Deactivate cashier, customer, product, and store
        $this->cashierA->update(['is_active' => false]);
        $customer->update(['is_active' => false]);
        $product->update(['is_active' => false]);
        $this->storeA1->update(['is_active' => false]);

        $this->actingAs($this->adminA);
        setPermissionsTeamId($this->companyA->id);

        // Table renders deactivated cashier, archived customer, and closed store cleanly
        Livewire::test(ListSaleInvoices::class)
            ->assertCanSeeTableRecords([$invoice])
            ->assertSee('Alpha Former Cashier')
            ->assertSee('Archived VIP');

        // View page renders cleanly
        Livewire::test(ViewSaleInvoice::class, ['record' => $invoice->getRouteKey()])
            ->assertSuccessful();

        // /print/invoice/{type}/{id} renders faithfully with deactivated entities
        $response = $this->get(route('invoice.print', [
            'type' => InvoiceType::SaleInvoice->value,
            'id' => $invoice->id,
            'size' => 'thermal',
        ]));
        $response->assertOk();
        $response->assertSee($invoice->invoice_number);
        $response->assertSee('Archived VIP');
    }

    public function test_active_store_sale_and_purchase_returns_succeed_for_deactivated_parties_and_items_with_option_a_warnings(): void
    {
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->companyA->id, 'store_id' => $this->storeA1->id]);
        $product = Product::factory()->create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'name_en' => 'Discontinued Espresso',
            'name_ar' => 'إسبريسو متوقف',
            'is_active' => true,
        ]);
        $variant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'name_en' => '250g Pack',
            'name_ar' => 'عبوة 250 جم',
            'retail_price' => 100,
            'purchase_price' => 60,
            'is_active' => true,
        ]);
        $customer = Customer::factory()->create(['company_id' => $this->companyA->id, 'name' => 'Inactive Buyer', 'is_active' => true]);
        $vendor = Vendor::create(['company_id' => $this->companyA->id, 'name' => 'Inactive Supplier', 'is_active' => true]);

        // 1. Finalize original Sale & Purchase Invoices while everything is active
        $saleInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'customer_id' => $customer->id,
            'status' => SaleInvoiceStatus::Draft,
            'payment_method' => PaymentMethod::Cash,
            'created_by' => $this->adminA->id,
        ]);
        $saleItem = SaleInvoiceItem::create([
            'sale_invoice_id' => $saleInvoice->id,
            'product_variant_id' => $variant->id,
            'price_type' => PriceType::Retail,
            'quantity' => 3,
            'unit_price' => 100,
            'subtotal' => 300,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 300,
        ]);
        SaleInvoiceService::make()->recalculateTotals($saleInvoice);
        SaleInvoiceService::make()->finalize($saleInvoice, userId: $this->adminA->id);

        $purchaseInvoice = PurchaseInvoice::create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'vendor_id' => $vendor->id,
            'invoice_number' => 'PI-HIST-001',
            'status' => PurchaseInvoiceStatus::Draft,
            'received_at' => now(),
            'created_by' => $this->adminA->id,
        ]);
        $purchaseItem = PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $purchaseInvoice->id,
            'product_variant_id' => $variant->id,
            'quantity' => 5,
            'unit_cost' => 60,
            'subtotal' => 300,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 300,
        ]);
        PurchaseInvoiceService::make()->recalculateTotals($purchaseInvoice);
        PurchaseInvoiceService::make()->finalize($purchaseInvoice);

        // Now deactivate customer, vendor, and variant on the ACTIVE store
        $customer->update(['is_active' => false]);
        $vendor->update(['is_active' => false]);
        $variant->update(['is_active' => false]);

        $this->actingAs($this->adminA);
        setPermissionsTeamId($this->companyA->id);

        // Option A modal warning helper detects the deactivated item and embeds warning text
        $saleReturnDraft = SaleReturnInvoice::factory()->create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'original_invoice_id' => $saleInvoice->id,
            'customer_id' => $customer->id,
            'status' => SaleReturnStatus::Draft,
            'refund_method' => PaymentMethod::Cash,
            'created_by' => $this->adminA->id,
        ]);
        SaleReturnInvoiceItem::create([
            'sale_return_invoice_id' => $saleReturnDraft->id,
            'original_item_id' => $saleItem->id,
            'product_variant_id' => $variant->id,
            'quantity' => 1,
            'unit_price' => 100,
            'effective_unit_refund' => 100,
            'item_refund_total' => 100,
        ]);

        $inactiveSaleNames = ReturnInactiveItemHelper::inactiveItemNamesForDocument($saleReturnDraft);
        $this->assertSame([$variant->full_qualified_name], $inactiveSaleNames);

        $saleModalDesc = SaleReturnInvoiceForm::finalizeModalDescription(
            baseDescription: __('sale_return.finalize_confirm_body'),
            storeId: $this->storeA1->id,
            refundMethod: PaymentMethod::Cash,
            refundCashSource: null,
            inactiveItemNames: $inactiveSaleNames,
        );
        $this->assertInstanceOf(HtmlString::class, $saleModalDesc);
        $this->assertStringContainsString($variant->full_qualified_name, $saleModalDesc->toHtml());
        $this->assertStringContainsString(
            e(__('sale_return.finalize_inactive_items_warning', ['items' => $variant->full_qualified_name])),
            $saleModalDesc->toHtml()
        );

        // Inline banner renders on CreateSaleReturnInvoice when deactivated item is added
        Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm([
                'original_invoice_id' => $saleInvoice->id,
                'invoice_number_input' => $saleInvoice->invoice_number,
                'customer_id' => $customer->id,
                'store_id' => $this->storeA1->id,
                'items' => [
                    'item_'.$saleItem->id => [
                        'original_item_id' => $saleItem->id,
                        'product_variant_id' => $variant->id,
                        'max_returnable' => 3,
                        'quantity' => 1,
                        'unit_price' => 100,
                        'effective_unit_refund' => 100,
                        'item_refund_total' => 100,
                    ],
                ],
            ])
            ->assertSee(__('sale_return.inactive_items_banner_title'))
            ->assertSee($variant->full_qualified_name);

        // Finalize Sale Return on active store succeeds even though customer & variant are inactive
        $stockBeforeSaleReturn = (float) $variant->fresh()->quantity;
        SaleInvoiceService::make()->finalizeReturn($saleReturnDraft, userId: $this->adminA->id);
        $this->assertTrue($saleReturnDraft->fresh()->isFinalized());
        $this->assertSame($stockBeforeSaleReturn + 1.0, (float) $variant->fresh()->quantity);

        // Once finalized, ViewSaleReturnInvoice does NOT show the pre-finalization warning banner
        Livewire::test(ViewSaleReturnInvoice::class, ['record' => $saleReturnDraft->getRouteKey()])
            ->assertSuccessful()
            ->assertDontSee(__('sale_return.inactive_items_banner_title'));

        // Purchase Return Option A warnings & finalization on active store with inactive vendor & variant
        $purchaseReturnDraft = PurchaseReturn::create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'vendor_id' => $vendor->id,
            'original_invoice_id' => $purchaseInvoice->id,
            'return_number' => 'PR-HIST-001',
            'status' => PurchaseReturnStatus::Draft,
            'returned_at' => now(),
            'return_reason' => 'Defective batch',
            'created_by' => $this->adminA->id,
        ]);
        PurchaseReturnItem::create([
            'purchase_return_id' => $purchaseReturnDraft->id,
            'original_item_id' => $purchaseItem->id,
            'product_variant_id' => $variant->id,
            'quantity' => 2,
            'unit_cost' => 60,
            'effective_unit_refund' => 60,
            'subtotal' => 120,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 120,
        ]);

        $inactivePurchaseNames = ReturnInactiveItemHelper::inactiveItemNamesForDocument($purchaseReturnDraft);
        $purchaseModalDesc = PurchaseReturnForm::finalizeModalDescription(
            baseDescription: __('purchase_return.finalize_confirm_body'),
            inactiveItemNames: $inactivePurchaseNames,
        );
        $this->assertInstanceOf(HtmlString::class, $purchaseModalDesc);
        $this->assertStringContainsString($variant->full_qualified_name, $purchaseModalDesc->toHtml());

        Livewire::test(CreatePurchaseReturn::class)
            ->fillForm([
                'original_invoice_id' => $purchaseInvoice->id,
                'invoice_number_input' => $purchaseInvoice->invoice_number,
                'vendor_id' => $vendor->id,
                'store_id' => $this->storeA1->id,
                'items' => [
                    'item_'.$purchaseItem->id => [
                        'original_item_id' => $purchaseItem->id,
                        'product_variant_id' => $variant->id,
                        'quantity' => 2,
                        'max_returnable' => 5,
                        'unit_cost' => 60,
                        'effective_unit_refund' => 60,
                        'subtotal' => 120,
                    ],
                ],
            ])
            ->assertSee(__('purchase_return.inactive_items_banner_title'))
            ->assertSee($variant->full_qualified_name);

        $stockBeforePurchaseReturn = (float) $variant->fresh()->quantity;
        PurchaseInvoiceService::make()->finalizeReturn($purchaseReturnDraft, userId: $this->adminA->id);
        $this->assertTrue($purchaseReturnDraft->fresh()->isFinalized());
        $this->assertSame($stockBeforePurchaseReturn - 2.0, (float) $variant->fresh()->quantity);

        // Once finalized, ViewPurchaseReturn does NOT show the pre-finalization warning banner
        Livewire::test(ViewPurchaseReturn::class, ['record' => $purchaseReturnDraft->getRouteKey()])
            ->assertSuccessful()
            ->assertDontSee(__('purchase_return.inactive_items_banner_title'));
    }

    public function test_inactive_store_return_lookups_direct_urls_and_return_buttons_are_blocked(): void
    {
        $vendor = Vendor::create(['company_id' => $this->companyA->id, 'name' => 'Supplier A', 'is_active' => true]);

        $closedSaleInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'invoice_number' => 'SI-CLOSED-999',
            'status' => SaleInvoiceStatus::Finalized,
            'payment_method' => PaymentMethod::Cash,
            'created_by' => $this->adminA->id,
            'finalized_at' => now(),
        ]);

        $closedPurchaseInvoice = PurchaseInvoice::create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'vendor_id' => $vendor->id,
            'invoice_number' => 'PI-CLOSED-999',
            'status' => PurchaseInvoiceStatus::Finalized,
            'received_at' => now(),
            'created_by' => $this->adminA->id,
            'finalized_at' => now(),
        ]);

        // Close Store A1 while Store A2 stays active
        $this->storeA1->update(['is_active' => false]);

        $this->actingAs($this->adminA);
        setPermissionsTeamId($this->companyA->id);

        // 1. POS lookupReturnableInvoice rejects closed-store invoice even for Company Admin operating on active Store A2
        session()->put($this->adminA->posActiveStoreSessionKey(), $this->storeA2->id);
        $posComponent = Livewire::test(PosTerminal::class);
        $lookupRes = $posComponent->instance()->lookupReturnableInvoice('SI-CLOSED-999');
        $this->assertFalse($lookupRes['success']);
        $this->assertSame(__('deletion.inactive_store_operation_not_allowed'), $lookupRes['message']);

        // 2. Direct URL ?original_invoice_id=X redirects with danger notification on CreateSaleReturnInvoice & CreatePurchaseReturn
        Livewire::withQueryParams(['original_invoice_id' => $closedSaleInvoice->id])
            ->test(CreateSaleReturnInvoice::class)
            ->assertNotified(__('app.operation_failed'))
            ->assertRedirect();

        Livewire::withQueryParams(['original_invoice_id' => $closedPurchaseInvoice->id])
            ->test(CreatePurchaseReturn::class)
            ->assertNotified(__('app.operation_failed'))
            ->assertRedirect();

        // 3. Typing closed-store invoice number into invoice_number_input is rejected
        request()->query->remove('original_invoice_id');
        Livewire::withQueryParams([])
            ->test(CreateSaleReturnInvoice::class)
            ->set('data.invoice_number_input', 'SI-CLOSED-999')
            ->assertSet('data.original_invoice_id', null)
            ->assertNotified(__('app.operation_failed'));

        Livewire::withQueryParams([])
            ->test(CreatePurchaseReturn::class)
            ->set('data.invoice_number_input', 'PI-CLOSED-999')
            ->assertSet('data.original_invoice_id', null)
            ->assertNotified(__('app.operation_failed'));

        // 4. Table & View create_return / returnItems buttons are hidden for closed-store invoices
        Livewire::test(ListSaleInvoices::class)
            ->assertTableActionHidden('create_return', $closedSaleInvoice);

        Livewire::test(ViewSaleInvoice::class, ['record' => $closedSaleInvoice->getRouteKey()])
            ->assertActionHidden('create_return');

        Livewire::test(ListPurchaseInvoices::class)
            ->assertTableActionHidden('returnItems', $closedPurchaseInvoice);

        Livewire::test(ViewPurchaseInvoice::class, ['record' => $closedPurchaseInvoice->getRouteKey()])
            ->assertActionHidden('returnItems');
    }

    public function test_return_inactive_item_helper_skips_zero_quantity_filters_in_sql_and_formats_warnings(): void
    {
        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
        ]);

        $activeProduct = Product::factory()->create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'name_en' => 'Active Product',
            'name_ar' => 'منتج نشط',
            'is_active' => true,
        ]);
        $inactiveProduct = Product::factory()->create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'name_en' => 'Inactive Product',
            'name_ar' => 'منتج غير نشط',
            'is_active' => false,
        ]);

        $fullyActiveVariant = ProductVariant::factory()->create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'product_id' => $activeProduct->id,
            'uom_id' => $uom->id,
            'name_en' => 'Fully Active',
            'name_ar' => 'نشط بالكامل',
            'is_active' => true,
        ]);
        $inactiveVariant = ProductVariant::factory()->create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'product_id' => $activeProduct->id,
            'uom_id' => $uom->id,
            'name_en' => 'Inactive Variant',
            'name_ar' => 'متغير غير نشط',
            'is_active' => false,
        ]);
        $activeVariantOfInactiveProduct = ProductVariant::factory()->create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'product_id' => $inactiveProduct->id,
            'uom_id' => $uom->id,
            'name_en' => 'Under Inactive Product',
            'name_ar' => 'تحت منتج غير نشط',
            'is_active' => true,
        ]);

        // 1. Direct helper checks: skips qty <= 0, keeps qty > 0 or omitted, detects both inactive cases, deduplicates
        $this->assertSame([], ReturnInactiveItemHelper::inactiveItemNamesFromFormItems([
            ['product_variant_id' => $inactiveVariant->id, 'quantity' => 0],
            ['product_variant_id' => $inactiveVariant->id, 'quantity' => '0'],
            ['product_variant_id' => $activeVariantOfInactiveProduct->id, 'quantity' => -1],
            ['product_variant_id' => $fullyActiveVariant->id, 'quantity' => 2],
            'not-an-array',
        ]));

        $detectedNames = ReturnInactiveItemHelper::inactiveItemNamesFromFormItems([
            ['product_variant_id' => $fullyActiveVariant->id, 'quantity' => 1],
            ['product_variant_id' => $inactiveVariant->id, 'quantity' => 1],
            ['product_variant_id' => $inactiveVariant->id, 'quantity' => 3],
            ['product_variant_id' => $activeVariantOfInactiveProduct->id],
        ]);
        $this->assertEqualsCanonicalizing([
            $inactiveVariant->full_qualified_name,
            $activeVariantOfInactiveProduct->full_qualified_name,
        ], $detectedNames);

        // 2. Livewire inline banner hides when quantity = 0 and appears when quantity = 1 on both return forms
        $this->actingAs($this->adminA);
        setPermissionsTeamId($this->companyA->id);

        $saleInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'status' => SaleInvoiceStatus::Finalized,
            'invoice_number' => 'SI-RET-HELPER-001',
            'subtotal' => 150,
            'total_amount' => 150,
        ]);
        $saleItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $saleInvoice->id,
            'product_variant_id' => $inactiveVariant->id,
            'quantity' => 3,
            'unit_price' => 50,
            'subtotal' => 150,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 150,
        ]);

        $purchaseInvoice = PurchaseInvoice::create([
            'company_id' => $this->companyA->id,
            'store_id' => $this->storeA1->id,
            'invoice_number' => 'PI-RET-HELPER-001',
            'status' => PurchaseInvoiceStatus::Finalized,
            'received_at' => now(),
            'created_by' => $this->adminA->id,
        ]);
        $purchaseItem = PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $purchaseInvoice->id,
            'product_variant_id' => $activeVariantOfInactiveProduct->id,
            'quantity' => 3,
            'unit_cost' => 30,
            'subtotal' => 90,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 90,
        ]);

        Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm([
                'original_invoice_id' => $saleInvoice->id,
                'invoice_number_input' => $saleInvoice->invoice_number,
                'store_id' => $this->storeA1->id,
                'items' => [
                    'row_1' => [
                        'original_item_id' => $saleItem->id,
                        'product_variant_id' => $inactiveVariant->id,
                        'max_returnable' => 3,
                        'quantity' => 0,
                        'unit_price' => 50,
                        'effective_unit_refund' => 50,
                        'item_refund_total' => 0,
                    ],
                ],
            ])
            ->assertDontSee(__('sale_return.inactive_items_banner_title'))
            ->set('data.items.row_1.quantity', 1)
            ->assertSee(__('sale_return.inactive_items_banner_title'))
            ->assertSee($inactiveVariant->full_qualified_name);

        Livewire::test(CreatePurchaseReturn::class)
            ->fillForm([
                'original_invoice_id' => $purchaseInvoice->id,
                'invoice_number_input' => $purchaseInvoice->invoice_number,
                'store_id' => $this->storeA1->id,
                'items' => [
                    'row_1' => [
                        'original_item_id' => $purchaseItem->id,
                        'product_variant_id' => $activeVariantOfInactiveProduct->id,
                        'max_returnable' => 3,
                        'quantity' => 0,
                        'unit_cost' => 30,
                        'effective_unit_refund' => 30,
                        'line_total' => 0,
                    ],
                ],
            ])
            ->assertDontSee(__('purchase_return.inactive_items_banner_title'))
            ->set('data.items.row_1.quantity', 1)
            ->assertSee(__('purchase_return.inactive_items_banner_title'))
            ->assertSee($activeVariantOfInactiveProduct->full_qualified_name);

        // 3. Modal description formatter returns plain text when empty and escapes HTML when warnings exist
        $this->assertSame('Base text', ReturnInactiveItemHelper::formatModalDescriptionWithWarnings('Base text', []));

        $formatted = ReturnInactiveItemHelper::formatModalDescriptionWithWarnings('<b>Base</b>', ['<script>alert(1)</script>', 'Second warning']);
        $this->assertInstanceOf(HtmlString::class, $formatted);
        $html = $formatted->toHtml();
        $this->assertStringContainsString('&lt;b&gt;Base&lt;/b&gt;', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('Second warning', $html);
    }
}
