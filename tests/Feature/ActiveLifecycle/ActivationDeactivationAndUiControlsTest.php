<?php

namespace Tests\Feature\ActiveLifecycle;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\AdjustmentReason;
use App\Enums\CashShiftStatus;
use App\Enums\MovementDirection;
use App\Enums\PaymentMethod;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseReturnStatus;
use App\Enums\Roles;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SaleReturnStatus;
use App\Filament\Actions\SafeToggleActiveAction;
use App\Filament\Resources\Brands\Pages\ManageBrands;
use App\Filament\Resources\Customers\Pages\ManageCustomers;
use App\Filament\Resources\InvoiceExtraItemPresets\Pages\ListInvoiceExtraItemPresets;
use App\Filament\Resources\ProductCategories\Pages\ListProductCategories;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Filament\Resources\PurchaseInvoices\Pages\EditPurchaseInvoice;
use App\Filament\Resources\PurchaseInvoices\Pages\ViewPurchaseInvoice;
use App\Filament\Resources\PurchaseReturns\Pages\EditPurchaseReturn;
use App\Filament\Resources\PurchaseReturns\Pages\ViewPurchaseReturn;
use App\Filament\Resources\SaleInvoices\Pages\EditSaleInvoice;
use App\Filament\Resources\SaleInvoices\Pages\ViewSaleInvoice;
use App\Filament\Resources\SaleReturnInvoices\Pages\EditSaleReturnInvoice;
use App\Filament\Resources\SaleReturnInvoices\Pages\ViewSaleReturnInvoice;
use App\Filament\Resources\ShippingDestinations\Pages\ManageShippingDestinations;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Filament\Resources\Stores\Pages\ListStores;
use App\Filament\Resources\Stores\RelationManagers\UsersRelationManager;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Vendors\Pages\ListVendors;
use App\Filament\Tables\Columns\SafeActiveToggleColumn;
use App\Models\Brand;
use App\Models\CashShift;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InvoiceExtraItemPreset;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceItem;
use App\Models\SaleReturnInvoice;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class ActivationDeactivationAndUiControlsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $activeStore;

    private Store $closedStore;

    private User $companyAdmin;

    private User $storeManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        setPermissionsTeamId($this->company->id);

        $this->activeStore = Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);
        $this->closedStore = Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);

        $this->companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->companyAdmin->assignRole(Roles::COMPANY_ADMIN->value);

        $this->storeManager = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->activeStore->id,
            'is_active' => true,
        ]);
        $this->storeManager->assignRole(Roles::STORE_MANAGER->value);
    }

    public function test_safe_active_toggle_column_enforces_option_a_plus_and_frozen_store_protection_across_all_8_tables(): void
    {
        $brand = Brand::create(['company_id' => $this->company->id, 'name_en' => 'BrandX', 'name_ar' => 'براند', 'is_active' => true]);
        $customer = Customer::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);
        $vendor = Vendor::create(['company_id' => $this->company->id, 'name' => 'VendorX', 'is_active' => true]);

        $uomClosed = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id]);
        $closedProduct = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id, 'is_active' => true]);
        $closedVariant = ProductVariant::factory()->withStock(5)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'product_id' => $closedProduct->id,
            'uom_id' => $uomClosed->id,
            'is_active' => true,
        ]);
        $closedCategory = ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id, 'is_active' => true]);
        $closedDest = ShippingDestination::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id, 'name' => 'Closed Zone', 'is_active' => true]);
        $closedPreset = InvoiceExtraItemPreset::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id, 'is_active' => true]);

        $this->closedStore->update(['is_active' => false]);

        // 1. Store Manager cannot toggle Brand, Customer, or Vendor (Option A+ Company-Level lock)
        $this->actingAs($this->storeManager);
        foreach ([
            ManageBrands::class => $brand,
            ManageCustomers::class => $customer,
            ListVendors::class => $vendor,
        ] as $pageClass => $record) {
            $component = Livewire::test($pageClass);
            $this->assertTrue($component->instance()->getTable()->getColumn('is_active')->isDisabled());
            $component->call('updateTableColumnState', 'is_active', (string) $record->getKey(), false);
            $this->assertTrue((bool) $record->fresh()->is_active);
        }

        // 2. Company Admin CAN toggle Brand, Customer, Vendor
        $this->actingAs($this->companyAdmin);
        foreach ([
            ManageBrands::class => $brand,
            ManageCustomers::class => $customer,
            ListVendors::class => $vendor,
        ] as $pageClass => $record) {
            $component = Livewire::test($pageClass);
            $this->assertFalse($component->instance()->getTable()->getColumn('is_active')->isDisabled());
            $component->call('updateTableColumnState', 'is_active', (string) $record->getKey(), false);
            $this->assertFalse((bool) $record->fresh()->is_active);
        }

        // 3. On closed store, all 5 store-owned tables disable SafeActiveToggleColumn and leave DB untouched (zero 500s)
        foreach ([
            ListProducts::class => [$closedProduct, []],
            ListProductCategories::class => [$closedCategory, []],
            ManageShippingDestinations::class => [$closedDest, []],
            ListInvoiceExtraItemPresets::class => [$closedPreset, []],
            VariantsRelationManager::class => [$closedVariant, ['ownerRecord' => $closedProduct->fresh(['store']), 'pageClass' => EditProduct::class]],
        ] as $pageClass => [$record, $params]) {
            $component = Livewire::test($pageClass, $params);
            $column = $component->instance()->getTable()->getColumn('is_active')->record($record->fresh(['store']));
            $this->assertTrue($column->isDisabled(), "{$pageClass} SafeActiveToggleColumn must be disabled for closed-store record.");

            // Direct state update call is safely rejected without 500 and DB remains true
            $component->call('updateTableColumnState', 'is_active', (string) $record->getKey(), false);
            $this->assertTrue((bool) $record->fresh()->is_active);
        }
    }

    public function test_safe_active_toggle_form_component_and_edit_user_edit_store_header_action_contracts(): void
    {
        // Store Manager opening ListVendors create modal does NOT see is_active (hidden by SafeActiveToggle)
        $this->actingAs($this->storeManager);
        Livewire::test(ListVendors::class)
            ->mountAction('create')
            ->assertFormFieldIsHidden('is_active');

        // Company Admin DOES see is_active in ListVendors create modal
        $this->actingAs($this->companyAdmin);
        Livewire::test(ListVendors::class)
            ->mountAction('create')
            ->assertFormFieldIsVisible('is_active');

        // On EditStore, is_active is hidden on form, stripped on save, and tampering data.is_active = false MUST NOT revoke active store sessions
        config()->set('session.driver', 'database');
        $activeStoreToken = Str::random(60);
        $this->storeManager->forceFill(['remember_token' => $activeStoreToken])->save();
        DB::table('sessions')->insert([
            'id' => 'active-store-session-1',
            'user_id' => $this->storeManager->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => 'test',
            'last_activity' => time(),
        ]);

        Livewire::test(EditStore::class, ['record' => $this->activeStore->getRouteKey()])
            ->assertFormFieldIsHidden('is_active')
            ->set('data.is_active', false)
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue((bool) $this->activeStore->fresh()->is_active);
        $this->assertDatabaseHas('sessions', ['id' => 'active-store-session-1', 'user_id' => $this->storeManager->id]);
        $this->assertSame($activeStoreToken, $this->storeManager->fresh()->remember_token);

        // On EditUser, is_active is hidden on form, stripped on save (without revoking active sessions), and toggleActive header action enforces open-shift guard & toggles cleanly
        $cashierToken = Str::random(60);
        $cashier = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->activeStore->id,
            'is_active' => true,
            'remember_token' => $cashierToken,
        ]);
        $cashier->assignRole(Roles::CASHIER->value);

        DB::table('sessions')->insert([
            'id' => 'active-cashier-session-1',
            'user_id' => $cashier->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => 'test',
            'last_activity' => time(),
        ]);

        Livewire::test(EditUser::class, ['record' => $cashier->getRouteKey()])
            ->assertFormFieldIsHidden('is_active')
            ->set('data.is_active', false)
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue((bool) $cashier->fresh()->is_active);
        $this->assertDatabaseHas('sessions', ['id' => 'active-cashier-session-1', 'user_id' => $cashier->id]);
        $this->assertSame($cashierToken, $cashier->fresh()->remember_token);

        $openShift = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->activeStore->id,
            'user_id' => $cashier->id,
            'status' => CashShiftStatus::Open,
        ]);

        // toggleActive header action blocks while open shift exists
        Livewire::test(EditUser::class, ['record' => $cashier->getRouteKey()])
            ->callAction('toggleActive')
            ->assertNotified(__('deletion.deactivation_blocked_title'));
        $this->assertTrue((bool) $cashier->fresh()->is_active);

        // Close shift -> toggleActive header action deactivates, then reactivates cleanly
        $openShift->update(['status' => CashShiftStatus::Closed, 'closed_at' => now()]);

        Livewire::test(EditUser::class, ['record' => $cashier->getRouteKey()])
            ->callAction('toggleActive')
            ->assertNotified(__('app.deactivated_successfully'));
        $this->assertFalse((bool) $cashier->fresh()->is_active);

        Livewire::test(EditUser::class, ['record' => $cashier->getRouteKey()])
            ->callAction('toggleActive')
            ->assertNotified(__('app.activated_successfully'));
        $this->assertTrue((bool) $cashier->fresh()->is_active);
    }

    public function test_closed_store_ui_read_only_behavior_redirects_and_option_b_edit_product(): void
    {
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id]);
        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'name_en' => 'Frozen Branch Laptop',
            'name_ar' => 'لابتوب فرع مغلق',
            'is_active' => true,
        ]);
        $variant = ProductVariant::factory()->withStock(0)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'is_active' => true,
        ]);

        $vendor = Vendor::create(['company_id' => $this->company->id, 'name' => 'Supplier Z', 'is_active' => true]);

        $draftSale = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'status' => SaleInvoiceStatus::Draft,
            'created_by' => $this->companyAdmin->id,
        ]);
        $finalSale = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'status' => SaleInvoiceStatus::Finalized,
            'created_by' => $this->companyAdmin->id,
        ]);
        $draftSaleReturn = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'original_invoice_id' => $finalSale->id,
            'status' => SaleReturnStatus::Draft,
            'created_by' => $this->companyAdmin->id,
        ]);
        $draftPurchase = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'vendor_id' => $vendor->id,
            'invoice_number' => 'PI-RO-001',
            'status' => PurchaseInvoiceStatus::Draft,
            'received_at' => now(),
            'created_by' => $this->companyAdmin->id,
        ]);
        $draftPurchaseReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'vendor_id' => $vendor->id,
            'original_invoice_id' => $draftPurchase->id,
            'return_number' => 'PR-RO-001',
            'status' => PurchaseReturnStatus::Draft,
            'returned_at' => now(),
            'return_reason' => 'Test',
            'created_by' => $this->companyAdmin->id,
        ]);

        // Close store
        $this->closedStore->update(['is_active' => false]);

        $this->actingAs($this->companyAdmin);

        // 1. All 4 closed-store draft Edit* document pages redirect to View
        Livewire::test(EditSaleInvoice::class, ['record' => $draftSale->getRouteKey()])->assertRedirect();
        Livewire::test(EditPurchaseInvoice::class, ['record' => $draftPurchase->getRouteKey()])->assertRedirect();
        Livewire::test(EditSaleReturnInvoice::class, ['record' => $draftSaleReturn->getRouteKey()])->assertRedirect();
        Livewire::test(EditPurchaseReturn::class, ['record' => $draftPurchaseReturn->getRouteKey()])->assertRedirect();

        // 2. FinalizeDocumentAction & Edit hidden on ViewSaleInvoice / ViewPurchaseInvoice for closed-store drafts
        Livewire::test(ViewSaleInvoice::class, ['record' => $draftSale->getRouteKey()])
            ->assertActionHidden('finalize')
            ->assertActionHidden('edit')
            ->assertActionVisible('delete');

        Livewire::test(ViewPurchaseInvoice::class, ['record' => $draftPurchase->getRouteKey()])
            ->assertActionHidden('finalize')
            ->assertActionHidden('edit')
            ->assertActionVisible('delete');

        // 3. Option B: EditProduct opens cleanly in read-only mode with Store Closed callout and no Save action
        $editProduct = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertSuccessful()
            ->assertSee(__('deletion.store_closed_product_title'))
            ->assertActionDoesNotExist('save');

        $this->assertTrue($editProduct->instance()->form->isDisabled());

        $activeProduct = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->activeStore->id,
        ]);
        Livewire::test(EditProduct::class, ['record' => $activeProduct->getRouteKey()])
            ->assertSuccessful()
            ->assertDontSee(__('deletion.store_closed_product_title'));

        // 4. VariantsRelationManager on closed-store product disables all 4 toggle columns, hides create/edit/adjustStock, keeps viewHistory & delete visible
        $variantsRm = Livewire::test(VariantsRelationManager::class, [
            'ownerRecord' => $product->fresh(['store']),
            'pageClass' => EditProduct::class,
        ])
            ->assertSuccessful()
            ->assertTableActionHidden('edit', $variant)
            ->assertTableActionHidden('adjustStock', $variant)
            ->assertTableActionVisible('viewHistory', $variant)
            ->assertTableActionVisible('delete', $variant);

        $this->assertTrue($variantsRm->instance()->getTable()->getAction('create')->isHidden());

        foreach (['retail_is_price_negotiable', 'wholesale_is_price_negotiable', 'wholesale_enabled', 'is_active'] as $toggleCol) {
            $col = $variantsRm->instance()->getTable()->getColumn($toggleCol)->record($variant->fresh(['store']));
            $this->assertTrue($col->isDisabled(), "VariantsRelationManager column [{$toggleCol}] must be disabled on closed store.");
        }
    }

    public function test_handles_business_logic_record_saves_and_adjust_stock_halt_with_rollback_without_500(): void
    {
        $this->actingAs($this->companyAdmin);

        // Store-level manager submits ListProducts create modal while their assigned store becomes closed mid-tab -> Hits BelongsToStore::creating + modal BusinessLogicException catch (no 500)
        $closedManager = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'is_active' => true,
        ]);
        $closedManager->assignRole(Roles::STORE_MANAGER->value);

        $this->actingAs($closedManager);
        $component = Livewire::test(ListProducts::class)
            ->mountAction('create')
            ->fillForm([
                'name_en' => 'Mid-Tab Closed Product',
                'name_ar' => 'منتج فرع أُغلق',
                'is_active' => true,
            ]);

        $this->closedStore->update(['is_active' => false]);

        $component->callMountedAction()
            ->assertNotified(__('app.operation_failed'));

        $this->assertDatabaseMissing('products', ['name_en' => 'Mid-Tab Closed Product']);

        // Modal CreateAction on ListProductCategories also catches BusinessLogicException & halts cleanly without 500
        Livewire::test(ListProductCategories::class)
            ->callAction('create', data: [
                'name_en' => 'Mid-Tab Closed Category',
                'name_ar' => 'تصنيف فرع مغلق',
                'is_active' => true,
            ])
            ->assertNotified(__('app.operation_failed'));
        $this->assertDatabaseMissing('product_categories', ['name_en' => 'Mid-Tab Closed Category']);

        // Real CreateRecord page (CreateUser) as store-level manager hits HandlesBusinessLogicExceptions and resets $this->record to null
        $this->closedStore->update(['is_active' => true]);

        $userComponent = Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Mid-Tab Closed Store User',
                'email' => 'midtab-closed@example.test',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => Roles::CASHIER->value,
                'is_active' => true,
            ]);

        $this->closedStore->update(['is_active' => false]);

        $userComponent->call('create')
            ->assertNotified(__('app.operation_failed'));

        $this->assertNull($userComponent->instance()->getRecord());
        $this->assertDatabaseMissing('users', ['email' => 'midtab-closed@example.test']);

        $this->actingAs($this->companyAdmin);

        // VariantsRelationManager::adjustStock halts cleanly on InsufficientStockException
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id]);
        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id]);
        $variant = ProductVariant::factory()->withStock(2)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->activeStore->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
        ]);

        Livewire::test(VariantsRelationManager::class, [
            'ownerRecord' => $product->fresh(['store']),
            'pageClass' => EditProduct::class,
        ])
            ->callTableAction('adjustStock', $variant, data: [
                'direction' => MovementDirection::Out->value,
                'quantity' => 50,
                'reason' => AdjustmentReason::Damaged->value,
                'notes' => 'Too much',
            ])
            ->assertNotified(__('inventory.insufficient_stock'));

        $this->assertSame(2.0, (float) $variant->fresh()->quantity);
    }

    public function test_all_five_new_ternary_is_active_filters_and_preset_store_filter_work_accurately(): void
    {
        $this->actingAs($this->companyAdmin);

        $activeCustomer = Customer::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);
        $inactiveCustomer = Customer::factory()->create(['company_id' => $this->company->id, 'is_active' => false]);

        Livewire::test(ManageCustomers::class)
            ->filterTable('is_active', true)
            ->assertCanSeeTableRecords([$activeCustomer])
            ->assertCanNotSeeTableRecords([$inactiveCustomer])
            ->filterTable('is_active', false)
            ->assertCanSeeTableRecords([$inactiveCustomer])
            ->assertCanNotSeeTableRecords([$activeCustomer]);

        $activeBrand = Brand::create(['company_id' => $this->company->id, 'name_en' => 'ActBrand', 'name_ar' => 'نشط', 'is_active' => true]);
        $inactiveBrand = Brand::create(['company_id' => $this->company->id, 'name_en' => 'InactBrand', 'name_ar' => 'معطل', 'is_active' => false]);

        Livewire::test(ManageBrands::class)
            ->filterTable('is_active', true)
            ->assertCanSeeTableRecords([$activeBrand])
            ->assertCanNotSeeTableRecords([$inactiveBrand]);

        $activeDest = ShippingDestination::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'name' => 'ActDest', 'is_active' => true]);
        $inactiveDest = ShippingDestination::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'name' => 'InactDest', 'is_active' => false]);

        Livewire::test(ManageShippingDestinations::class)
            ->filterTable('is_active', true)
            ->assertCanSeeTableRecords([$activeDest])
            ->assertCanNotSeeTableRecords([$inactiveDest]);

        $activePresetA = InvoiceExtraItemPreset::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'is_active' => true]);
        $inactivePresetA = InvoiceExtraItemPreset::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'is_active' => false]);
        $activePresetB = InvoiceExtraItemPreset::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id, 'is_active' => true]);

        Livewire::test(ListInvoiceExtraItemPresets::class)
            ->filterTable('is_active', true)
            ->assertCanSeeTableRecords([$activePresetA, $activePresetB])
            ->assertCanNotSeeTableRecords([$inactivePresetA])
            ->resetTableFilters()
            ->filterTable('store_id', $this->activeStore->id)
            ->assertCanSeeTableRecords([$activePresetA, $inactivePresetA])
            ->assertCanNotSeeTableRecords([$activePresetB]);

        $activeStaff = User::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'is_active' => true]);
        $inactiveStaff = User::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'is_active' => false]);

        Livewire::test(UsersRelationManager::class, [
            'ownerRecord' => $this->activeStore,
            'pageClass' => EditStore::class,
        ])
            ->filterTable('is_active', true)
            ->assertCanSeeTableRecords([$activeStaff])
            ->assertCanNotSeeTableRecords([$inactiveStaff]);
    }

    public function test_edit_sale_invoice_mid_tab_store_deactivation_shows_notification_without_500(): void
    {
        $this->actingAs($this->companyAdmin);

        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id]);
        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id]);
        $variant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->activeStore->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 50,
        ]);

        $draftInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->activeStore->id,
            'status' => SaleInvoiceStatus::Draft,
            'payment_method' => PaymentMethod::Cash,
            'notes' => 'Original Draft Notes',
            'subtotal' => 50,
            'total_amount' => 50,
        ]);

        $draftItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $draftInvoice->id,
            'product_variant_id' => $variant->id,
            'quantity' => 1,
            'unit_price' => 50,
            'subtotal' => 50,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 50,
        ]);

        // Open EditSaleInvoice while store is active
        $component = Livewire::test(EditSaleInvoice::class, ['record' => $draftInvoice->getRouteKey()])
            ->assertSuccessful();

        $itemKey = array_key_first($component->get('data.items'));
        $this->assertNotNull($itemKey);

        // Deactivate the owning store mid-tab
        $this->activeStore->update(['is_active' => false]);

        // Saving draft triggers ProtectsFinalizedDocumentItem::saving() during saveRelationships()
        $component
            ->set('data.notes', 'Updated Mid-Tab Notes')
            ->set("data.items.{$itemKey}.quantity", 2)
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified(__('app.operation_failed'));

        $this->assertSame('Original Draft Notes', $draftInvoice->fresh()->notes);
        $this->assertSame(1.0, (float) $draftItem->fresh()->quantity);
    }

    public function test_store_closed_callouts_render_context_specific_guidance_and_stay_hidden_for_active_stores(): void
    {
        $this->actingAs($this->companyAdmin);

        $activeSale = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->activeStore->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        $closedDraftSale = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        $closedFinalSale = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
        ]);
        $closedDraftPurchase = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'invoice_number' => 'PI-CALLOUT-'.Str::upper(Str::random(5)),
            'status' => PurchaseInvoiceStatus::Draft,
            'received_at' => now(),
            'created_by' => $this->companyAdmin->id,
        ]);
        $closedFinalSaleReturn = SaleReturnInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'original_invoice_id' => $closedFinalSale->id,
        ]);
        $closedDraftPurchaseReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'original_invoice_id' => $closedDraftPurchase->id,
            'return_number' => 'PR-CALLOUT-'.Str::upper(Str::random(5)),
            'status' => PurchaseReturnStatus::Draft,
            'returned_at' => now(),
            'return_reason' => 'Test',
            'created_by' => $this->companyAdmin->id,
        ]);

        $closedStoreUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'is_active' => true,
        ]);
        $activeStoreUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->activeStore->id,
            'is_active' => true,
        ]);
        $otherCompanyUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);

        $this->closedStore->update(['is_active' => false]);

        // ViewSaleInvoice: draft, finalized, and active store
        Livewire::test(ViewSaleInvoice::class, ['record' => $closedDraftSale->getRouteKey()])
            ->assertSuccessful()
            ->assertSee(__('deletion.store_closed_document_draft_title'))
            ->assertSee(__('deletion.store_closed_document_draft_body'));

        Livewire::test(ViewSaleInvoice::class, ['record' => $closedFinalSale->getRouteKey()])
            ->assertSuccessful()
            ->assertSee(__('deletion.store_closed_document_finalized_title'))
            ->assertSee(__('deletion.store_closed_invoice_finalized_body'));

        Livewire::test(ViewSaleInvoice::class, ['record' => $activeSale->getRouteKey()])
            ->assertSuccessful()
            ->assertDontSee(__('deletion.store_closed_document_draft_title'))
            ->assertDontSee(__('deletion.store_closed_document_finalized_title'));

        // ViewPurchaseInvoice: draft on closed store
        Livewire::test(ViewPurchaseInvoice::class, ['record' => $closedDraftPurchase->getRouteKey()])
            ->assertSuccessful()
            ->assertSee(__('deletion.store_closed_document_draft_title'));

        // ViewSaleReturnInvoice: finalized return on closed store
        Livewire::test(ViewSaleReturnInvoice::class, ['record' => $closedFinalSaleReturn->getRouteKey()])
            ->assertSuccessful()
            ->assertSee(__('deletion.store_closed_document_finalized_title'))
            ->assertSee(__('deletion.store_closed_return_finalized_body'));

        // ViewPurchaseReturn: draft on closed store
        Livewire::test(ViewPurchaseReturn::class, ['record' => $closedDraftPurchaseReturn->getRouteKey()])
            ->assertSuccessful()
            ->assertSee(__('deletion.store_closed_document_draft_title'));

        // EditStore: inactive vs. active
        Livewire::test(EditStore::class, ['record' => $this->closedStore->getRouteKey()])
            ->assertSuccessful()
            ->assertSee(__('deletion.store_closed_inactive_store_title'));

        Livewire::test(EditStore::class, ['record' => $this->activeStore->getRouteKey()])
            ->assertSuccessful()
            ->assertDontSee(__('deletion.store_closed_inactive_store_title'));

        // EditUser: closed store vs. active store vs. company-level
        Livewire::test(EditUser::class, ['record' => $closedStoreUser->getRouteKey()])
            ->assertSuccessful()
            ->assertSee(__('deletion.store_closed_user_title'));

        Livewire::test(EditUser::class, ['record' => $activeStoreUser->getRouteKey()])
            ->assertSuccessful()
            ->assertDontSee(__('deletion.store_closed_user_title'));

        Livewire::test(EditUser::class, ['record' => $otherCompanyUser->getRouteKey()])
            ->assertSuccessful()
            ->assertDontSee(__('deletion.store_closed_user_title'));
    }

    public function test_safe_active_toggle_column_composes_caller_disabled_and_tooltip_with_governance(): void
    {
        $this->actingAs($this->companyAdmin);

        $lockedProduct = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->activeStore->id,
            'name_en' => 'Locked By Caller',
        ]);
        $normalProduct = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->activeStore->id,
            'name_en' => 'Normal Product',
        ]);
        $closedProduct = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'name_en' => 'Closed Store Product',
        ]);
        $this->closedStore->update(['is_active' => false]);
        $brand = Brand::create([
            'company_id' => $this->company->id,
            'name_en' => 'Test Brand',
            'name_ar' => 'براند تجريبي',
            'is_active' => true,
        ]);

        // Caller ->disabled() and ->tooltip() apply when built-in governance allows toggling
        $customColumn = SafeActiveToggleColumn::make()
            ->permission('update_product')
            ->disabled(static fn (Model $record): bool => $record->name_en === 'Locked By Caller')
            ->tooltip('Custom caller tooltip');

        $customColumn->record($lockedProduct->fresh(['store']));
        $this->assertTrue($customColumn->isDisabled());
        $this->assertSame('Custom caller tooltip', $customColumn->getTooltip());

        $customColumn->record($normalProduct->fresh(['store']));
        $this->assertFalse($customColumn->isDisabled());
        $this->assertSame('Custom caller tooltip', $customColumn->getTooltip());

        // Caller ->disabled(false) and ->tooltip() cannot bypass closed-store freeze
        $overrideColumn = SafeActiveToggleColumn::make()
            ->permission('update_product')
            ->disabled(false)
            ->tooltip('Custom caller tooltip');

        $overrideColumn->record($closedProduct->fresh(['store']));
        $this->assertTrue($overrideColumn->isDisabled());
        $this->assertSame(__('deletion.store_closed_toggle_tooltip'), $overrideColumn->getTooltip());

        // Store manager cannot bypass Company-Level lock or missing permission with ->disabled(false)
        $this->actingAs($this->storeManager);

        $brandColumn = SafeActiveToggleColumn::make()
            ->permission('update_brand')
            ->disabled(false);
        $brandColumn->record($brand);
        $this->assertTrue($brandColumn->isDisabled());

        $missingPermissionColumn = SafeActiveToggleColumn::make()
            ->permission('non_existent_permission')
            ->disabled(false);
        $missingPermissionColumn->record($normalProduct->fresh(['store']));
        $this->assertTrue($missingPermissionColumn->isDisabled());
    }

    public function test_safe_toggle_active_action_works_consistently_on_stores_table_and_blocks_store_level_authorization(): void
    {
        // 1. Contract checks on SafeToggleActiveAction
        $this->assertSame('toggleActive', SafeToggleActiveAction::getDefaultName());

        $action = SafeToggleActiveAction::make();
        $this->assertTrue($action->isConfirmationRequired());

        $action->record($this->activeStore);
        $this->assertSame(__('app.deactivate'), $action->getLabel());
        $this->assertSame('heroicon-m-x-circle', $action->getIcon());
        $this->assertSame('danger', $action->getColor());

        $this->closedStore->update(['is_active' => false]);
        $action->record($this->closedStore);
        $this->assertSame(__('app.activate'), $action->getLabel());
        $this->assertSame('heroicon-m-check-circle', $action->getIcon());
        $this->assertSame('success', $action->getColor());

        // 2. Company Admin on StoresTable: blocked when open shift exists
        $openShift = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->activeStore->id,
            'user_id' => $this->storeManager->id,
            'status' => CashShiftStatus::Open,
        ]);

        $this->actingAs($this->companyAdmin);

        Livewire::test(ListStores::class)
            ->callAction(TestAction::make('toggleActive')->table($this->activeStore))
            ->assertNotified(__('deletion.deactivation_blocked_title'));

        $this->assertTrue((bool) $this->activeStore->fresh()->is_active);

        // Close shift -> deactivate, then reactivate cleanly
        $openShift->update(['status' => CashShiftStatus::Closed, 'closed_at' => now()]);

        Livewire::test(ListStores::class)
            ->callAction(TestAction::make('toggleActive')->table($this->activeStore))
            ->assertNotified(__('app.deactivated_successfully'));

        $this->assertFalse((bool) $this->activeStore->fresh()->is_active);

        Livewire::test(ListStores::class)
            ->callAction(TestAction::make('toggleActive')->table($this->activeStore))
            ->assertNotified(__('app.activated_successfully'));

        $this->assertTrue((bool) $this->activeStore->fresh()->is_active);

        // 3. Store Manager cannot see or authorize toggleActive on ListStores or EditStore even with store permissions
        $this->storeManager->givePermissionTo(['view_any_store', 'view_store', 'update_store']);
        $this->actingAs($this->storeManager);

        Livewire::test(ListStores::class)
            ->assertActionHidden(TestAction::make('toggleActive')->table($this->activeStore));

        Livewire::test(EditStore::class, ['record' => $this->activeStore->getRouteKey()])
            ->assertActionHidden('toggleActive');

        $editStoreComponent = Livewire::test(EditStore::class, ['record' => $this->activeStore->getRouteKey()]);
        $editToggleAction = $editStoreComponent->instance()->getAction('toggleActive');
        $this->assertNotNull($editToggleAction);
        $this->assertFalse($editToggleAction->isAuthorized());

        $listStoresComponent = Livewire::test(ListStores::class);
        $tableToggleAction = $listStoresComponent->instance()->getTable()->getAction('toggleActive');
        $this->assertNotNull($tableToggleAction);
        $tableToggleAction->record($this->activeStore);
        $this->assertFalse($tableToggleAction->isAuthorized());
    }
}
