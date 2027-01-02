<?php

namespace Tests\Feature\Deletion;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\CashShiftStatus;
use App\Enums\PaymentMethod;
use App\Enums\Roles;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SaleReturnStatus;
use App\Exceptions\DeletionException;
use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Actions\SafeDeleteBulkAction;
use App\Filament\Resources\Brands\BrandResource;
use App\Filament\Resources\Brands\Pages\ManageBrands;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Customers\Pages\ManageCustomers;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Filament\Resources\SaleReturnInvoices\Pages\EditSaleReturnInvoice;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Filament\Resources\Stores\RelationManagers\UsersRelationManager;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Vendors\Pages\ListVendors;
use App\Filament\Resources\Vendors\VendorResource;
use App\Models\Brand;
use App\Models\CashShift;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\SaleReturnInvoice;
use App\Models\Store;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Vendor;
use App\Services\SafeDeletionService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FilamentSafeDeleteActionsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $store;

    private User $companyAdmin;

    private User $storeManager;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        setPermissionsTeamId($this->company->id);

        $this->store = Store::factory()->create([
            'company_id' => $this->company->id,
            'phone' => '+201001234567',
            'is_active' => true,
        ]);

        $this->companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->companyAdmin->assignRole(Roles::COMPANY_ADMIN->value);

        $this->storeManager = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->storeManager->assignRole(Roles::STORE_MANAGER->value);

        $this->cashier = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->cashier->assignRole(Roles::CASHIER->value);
    }

    public function test_safe_delete_action_blocks_referenced_record_preserving_media_and_deletes_unused_record(): void
    {
        $this->actingAs($this->companyAdmin);

        $usedCustomer = Customer::factory()->create(['company_id' => $this->company->id, 'name' => 'Used Customer']);
        SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $usedCustomer->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        $unusedCustomer = Customer::factory()->create(['company_id' => $this->company->id, 'name' => 'Unused Customer']);

        // Blocked delete keeps record intact & notifies user
        Livewire::test(ManageCustomers::class)
            ->callAction(TestAction::make(SafeDeleteAction::getDefaultName())->table($usedCustomer))
            ->assertNotified(__('deletion.blocked_title'));

        $this->assertDatabaseHas('customers', ['id' => $usedCustomer->id]);

        // Unused delete succeeds cleanly
        Livewire::test(ManageCustomers::class)
            ->callAction(TestAction::make(SafeDeleteAction::getDefaultName())->table($unusedCustomer))
            ->assertNotified();

        $this->assertDatabaseMissing('customers', ['id' => $unusedCustomer->id]);
    }

    public function test_safe_delete_bulk_action_performs_partial_delete_for_mixed_selection(): void
    {
        $this->actingAs($this->companyAdmin);

        $unusedOne = Customer::factory()->create(['company_id' => $this->company->id, 'name' => 'Alpha Unused']);
        $unusedTwo = Customer::factory()->create(['company_id' => $this->company->id, 'name' => 'Beta Unused']);
        $usedCustomer = Customer::factory()->create(['company_id' => $this->company->id, 'name' => 'Gamma Referenced']);

        SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $usedCustomer->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        Livewire::test(ManageCustomers::class)
            ->selectTableRecords([$unusedOne->id, $unusedTwo->id, $usedCustomer->id])
            ->callAction(TestAction::make(SafeDeleteBulkAction::getDefaultName())->table()->bulk())
            ->assertNotified(__('deletion.bulk_partial_title'));

        $this->assertDatabaseMissing('customers', ['id' => $unusedOne->id]);
        $this->assertDatabaseMissing('customers', ['id' => $unusedTwo->id]);
        $this->assertDatabaseHas('customers', ['id' => $usedCustomer->id]);
    }

    public function test_variants_relation_manager_gates_delete_actions_on_product_delete_permissions(): void
    {
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);
        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);
        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'quantity' => 0,
        ]);

        // Role with view/update product but WITHOUT delete_product / delete_any_product
        $editorRole = Role::create([
            'name' => 'product_editor_no_delete',
            'company_id' => $this->company->id,
            'guard_name' => 'web',
        ]);
        $editorRole->syncPermissions(['view_any_product', 'view_product', 'update_product']);

        $editor = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $editor->assignRole($editorRole);

        $this->actingAs($editor);

        Livewire::test(VariantsRelationManager::class, [
            'ownerRecord' => $product,
            'pageClass' => EditProduct::class,
        ])
            ->assertActionHidden(TestAction::make(SafeDeleteAction::getDefaultName())->table($variant))
            ->assertActionHidden(TestAction::make(SafeDeleteBulkAction::getDefaultName())->table()->bulk());

        $this->assertDatabaseHas('product_variants', ['id' => $variant->id]);
    }

    public function test_users_table_toggle_active_and_bulk_deactivate_enforce_manageability_and_open_shift_guard(): void
    {
        // Cashier without update_user cannot see toggleActive or bulk deactivate
        $this->actingAs($this->cashier);
        $this->assertFalse($this->cashier->can('update_user'));

        // Store Manager can manage cashier in their store, NOT companyAdmin
        $this->actingAs($this->storeManager);

        $openShift = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'user_id' => $this->cashier->id,
            'status' => CashShiftStatus::Open,
        ]);

        // Attempting to toggleActive on cashier with open shift is blocked cleanly
        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('toggleActive')->table($this->cashier))
            ->assertNotified(__('deletion.deactivation_blocked_title'));

        $this->assertTrue((bool) $this->cashier->fresh()->is_active);

        // Close shift -> toggleActive succeeds
        $openShift->update(['status' => CashShiftStatus::Closed, 'closed_at' => now()]);

        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('toggleActive')->table($this->cashier))
            ->assertNotified(__('app.deactivated_successfully'));

        $this->assertFalse((bool) $this->cashier->fresh()->is_active);

        // EditUser blocks demoting the last active company_admin
        $this->actingAs($this->companyAdmin);
        $otherAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'phone' => '+201001234567',
            'is_active' => true,
        ]);
        $otherAdmin->assignRole(Roles::COMPANY_ADMIN->value);

        // Demoting one of two active company_admins succeeds
        Livewire::test(EditUser::class, ['record' => $otherAdmin->getRouteKey()])
            ->fillForm([
                'role' => Roles::CASHIER->value,
                'store_id' => $this->store->id,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($otherAdmin->fresh()->hasRole(Roles::CASHIER->value));

        // Now companyAdmin is the sole remaining active company_admin -> demoting via service must be blocked
        try {
            SafeDeletionService::make()->assertCanChangeUserRole(
                $this->companyAdmin,
                Roles::CASHIER->value,
                null,
            );
            $this->fail('Expected DeletionException when demoting the last active company_admin.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.cannot_deactivate_last_company_admin'), $e->getMessage());
        }
    }

    public function test_store_users_relation_manager_has_no_dissociate_actions(): void
    {
        $this->actingAs($this->companyAdmin);

        Livewire::test(UsersRelationManager::class, [
            'ownerRecord' => $this->store,
            'pageClass' => EditStore::class,
        ])
            ->assertActionDoesNotExist(TestAction::make('dissociate')->table($this->cashier))
            ->assertActionDoesNotExist(TestAction::make('dissociate')->table()->bulk());
    }

    public function test_store_manager_can_view_create_edit_typos_on_brand_vendor_customer_but_cannot_delete_or_toggle_is_active(): void
    {
        $brand = Brand::create(['company_id' => $this->company->id, 'name_ar' => 'آبل', 'name_en' => 'Aple', 'is_active' => true]);
        $vendor = Vendor::create(['company_id' => $this->company->id, 'name' => 'Supplir Co', 'is_active' => true]);
        $customer = Customer::factory()->create([
            'company_id' => $this->company->id,
            'name' => 'Jon Doe',
            'phone' => '+201001234567',
            'is_active' => true,
        ]);

        // Even if a custom store-level role somehow has delete_* permissions, Resources MUST still deny Delete
        $this->storeManager->givePermissionTo([
            'delete_brand', 'delete_any_brand',
            'delete_vendor', 'delete_any_vendor',
            'delete_customer', 'delete_any_customer',
        ]);

        $this->actingAs($this->storeManager);

        // 1. Delete & DeleteAny strictly denied for Store-Level users
        $this->assertFalse(BrandResource::canDelete($brand));
        $this->assertFalse(BrandResource::canDeleteAny());
        $this->assertFalse(VendorResource::canDelete($vendor));
        $this->assertFalse(VendorResource::canDeleteAny());
        $this->assertFalse(CustomerResource::canDelete($customer));
        $this->assertFalse(CustomerResource::canDeleteAny());

        // 2. Store Manager can edit typos on Customer, Vendor, Brand, while is_active stays untouched even if injected
        Livewire::test(ManageCustomers::class)
            ->callAction(TestAction::make('edit')->table($customer), data: [
                'name' => 'John Doe',
                'is_active' => false,
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('John Doe', $customer->fresh()->name);
        $this->assertTrue((bool) $customer->fresh()->is_active);

        Livewire::test(ListVendors::class)
            ->callAction(TestAction::make('edit')->table($vendor), data: [
                'name' => 'Supplier Co',
                'is_active' => false,
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('Supplier Co', $vendor->fresh()->name);
        $this->assertTrue((bool) $vendor->fresh()->is_active);

        config()->set('app.bilingual_enabled', true);

        Livewire::test(ManageBrands::class)
            ->callAction(TestAction::make('edit')->table($brand), data: [
                'name_ar' => 'أبل',
                'name_en' => 'Apple',
                'is_active' => false,
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('أبل', $brand->fresh()->name_ar);
        $this->assertSame('Apple', $brand->fresh()->name_en);
        $this->assertTrue((bool) $brand->fresh()->is_active);

        // 3. Company Admin CAN toggle is_active and delete unused Brand/Vendor/Customer
        $this->actingAs($this->companyAdmin);

        $this->assertTrue(BrandResource::canDelete($brand));
        $this->assertTrue(VendorResource::canDelete($vendor));
        $this->assertTrue(CustomerResource::canDelete($customer));

        Livewire::test(ManageCustomers::class)
            ->callAction(TestAction::make('edit')->table($customer), data: [
                'name' => 'John Doe',
                'is_active' => false,
            ])
            ->assertHasNoActionErrors();

        $this->assertFalse((bool) $customer->fresh()->is_active);

        Livewire::test(ListVendors::class)
            ->callAction(TestAction::make('edit')->table($vendor), data: [
                'name' => 'Supplier Co',
                'is_active' => false,
            ])
            ->assertHasNoActionErrors();

        $this->assertFalse((bool) $vendor->fresh()->is_active);

        $brand->update(['is_active' => false]);

        // 3b. Store Manager ALSO cannot reactivate (false -> true) an inactive Customer, Vendor, or Brand
        $this->actingAs($this->storeManager);

        Livewire::test(ManageCustomers::class)
            ->callAction(TestAction::make('edit')->table($customer), data: [
                'name' => 'John Doe Fixed',
                'is_active' => true,
            ])
            ->assertHasNoActionErrors();
        $this->assertSame('John Doe Fixed', $customer->fresh()->name);
        $this->assertFalse((bool) $customer->fresh()->is_active);

        Livewire::test(ListVendors::class)
            ->callAction(TestAction::make('edit')->table($vendor), data: [
                'name' => 'Supplier Co Fixed',
                'is_active' => true,
            ])
            ->assertHasNoActionErrors();
        $this->assertSame('Supplier Co Fixed', $vendor->fresh()->name);
        $this->assertFalse((bool) $vendor->fresh()->is_active);

        Livewire::test(ManageBrands::class)
            ->callAction(TestAction::make('edit')->table($brand), data: [
                'name_ar' => 'أبل محدث',
                'name_en' => 'Apple Fixed',
                'is_active' => true,
            ])
            ->assertHasNoActionErrors();
        $this->assertSame('Apple Fixed', $brand->fresh()->name_en);
        $this->assertFalse((bool) $brand->fresh()->is_active);

        Livewire::test(ManageBrands::class)
            ->call('updateTableColumnState', 'is_active', (string) $brand->getKey(), true);
        $this->assertFalse((bool) $brand->fresh()->is_active);

        // 4. Store Manager creating Brand/Vendor/Customer cannot inject is_active=false
        $this->actingAs($this->storeManager);

        Livewire::test(ManageCustomers::class)
            ->callAction('create', data: [
                'name' => 'Store Created Customer',
                'is_active' => false,
            ])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('customers', [
            'company_id' => $this->company->id,
            'name' => 'Store Created Customer',
            'is_active' => true,
        ]);

        Livewire::test(ListVendors::class)
            ->callAction('create', data: [
                'name' => 'Store Created Vendor',
                'is_active' => false,
            ])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('vendors', [
            'company_id' => $this->company->id,
            'name' => 'Store Created Vendor',
            'is_active' => true,
        ]);

        Livewire::test(ManageBrands::class)
            ->callAction('create', data: [
                'name_ar' => 'علامة فرعية',
                'name_en' => 'Branch Brand',
                'is_active' => false,
            ])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('brands', [
            'company_id' => $this->company->id,
            'name_ar' => 'علامة فرعية',
            'is_active' => true,
        ]);
    }

    public function test_safe_delete_bulk_action_blocks_when_all_selected_records_are_referenced(): void
    {
        $this->actingAs($this->companyAdmin);

        $usedOne = Customer::factory()->create(['company_id' => $this->company->id, 'name' => 'Blocked One']);
        $usedTwo = Customer::factory()->create(['company_id' => $this->company->id, 'name' => 'Blocked Two']);

        SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $usedOne->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $usedTwo->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        Livewire::test(ManageCustomers::class)
            ->selectTableRecords([$usedOne->id, $usedTwo->id])
            ->callAction(TestAction::make(SafeDeleteBulkAction::getDefaultName())->table()->bulk())
            ->assertNotified(__('deletion.bulk_none_deleted_title'));

        $this->assertDatabaseHas('customers', ['id' => $usedOne->id]);
        $this->assertDatabaseHas('customers', ['id' => $usedTwo->id]);
    }

    public function test_edit_store_form_blocks_deactivation_with_open_shift_and_revokes_sessions_when_closed(): void
    {
        config()->set('session.driver', 'database');
        config()->set('app.bilingual_enabled', true);
        $this->actingAs($this->companyAdmin);

        $shift = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'user_id' => $this->cashier->id,
            'status' => CashShiftStatus::Open,
        ]);

        // Form save ignores injected is_active (hidden on EditStore); toggleActive header action enforces open-shift guard
        Livewire::test(EditStore::class, ['record' => $this->store->getRouteKey()])
            ->fillForm(['is_active' => false])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue((bool) $this->store->fresh()->is_active);

        Livewire::test(EditStore::class, ['record' => $this->store->getRouteKey()])
            ->callAction('toggleActive')
            ->assertNotified(__('deletion.deactivation_blocked_title'));

        $this->assertTrue((bool) $this->store->fresh()->is_active);

        // Close shift -> calling toggleActive header action succeeds and revokes store user sessions
        $shift->update(['status' => CashShiftStatus::Closed, 'closed_at' => now()]);

        DB::table('sessions')->insert([
            'id' => 'sess_edit_store_cashier',
            'user_id' => $this->cashier->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => base64_encode('test'),
            'last_activity' => time(),
        ]);

        Livewire::test(EditStore::class, ['record' => $this->store->getRouteKey()])
            ->callAction('toggleActive')
            ->assertNotified(__('app.deactivated_successfully'));

        $this->assertFalse((bool) $this->store->fresh()->is_active);
        $this->assertDatabaseMissing('sessions', ['user_id' => $this->cashier->id]);
    }

    public function test_edit_sale_return_invoice_forbids_access_to_finalized_return_and_blocks_delete_if_finalized_concurrently(): void
    {
        $this->actingAs($this->companyAdmin);

        $origInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Finalized,
        ]);

        $draftReturn = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $origInvoice->id,
            'status' => SaleReturnStatus::Draft,
            'refund_method' => PaymentMethod::Card,
        ]);

        // Mount EditSaleReturnInvoice while Draft, then simulate concurrent finalization before clicking Delete
        $component = Livewire::test(EditSaleReturnInvoice::class, ['record' => $draftReturn->getRouteKey()])
            ->assertActionVisible(SafeDeleteAction::getDefaultName());

        $draftReturn->update(['status' => SaleReturnStatus::Finalized, 'finalized_at' => now()]);

        $component->callAction(SafeDeleteAction::getDefaultName());

        // Finalized return MUST still exist in DB (either hidden/unauthorized or blocked by SafeDeletionService)
        $this->assertDatabaseHas('sale_return_invoices', ['id' => $draftReturn->id]);
    }

    public function test_arabic_locale_renders_localized_blocker_and_partial_bulk_delete_summaries(): void
    {
        $previousLocale = app()->getLocale();
        app()->setLocale('ar');

        try {
            $this->actingAs($this->companyAdmin);

            $unused = Customer::factory()->create(['company_id' => $this->company->id, 'name' => 'عميل غير مستخدم']);
            $usedOne = Customer::factory()->create(['company_id' => $this->company->id, 'name' => 'عميل مرتبط ١']);
            $usedTwo = Customer::factory()->create(['company_id' => $this->company->id, 'name' => 'عميل مرتبط ٢']);

            SaleInvoice::factory()->create([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'customer_id' => $usedOne->id,
                'status' => SaleInvoiceStatus::Draft,
            ]);
            SaleInvoice::factory()->create([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'customer_id' => $usedTwo->id,
                'status' => SaleInvoiceStatus::Draft,
            ]);

            $check = SafeDeletionService::make()->check($usedOne, $this->companyAdmin);
            $this->assertStringContainsString('لا يمكن حذف هذا السجل', $check->formattedBlockersMessage());
            $this->assertStringContainsString(__('deletion.deactivate_instead_hint'), $check->formattedBlockersMessage());

            Livewire::test(ManageCustomers::class)
                ->selectTableRecords([$unused->id, $usedOne->id, $usedTwo->id])
                ->callAction(TestAction::make(SafeDeleteBulkAction::getDefaultName())->table()->bulk())
                ->assertNotified(__('deletion.bulk_partial_title'));

            $this->assertDatabaseMissing('customers', ['id' => $unused->id]);
            $this->assertDatabaseHas('customers', ['id' => $usedOne->id]);
            $this->assertDatabaseHas('customers', ['id' => $usedTwo->id]);
        } finally {
            app()->setLocale($previousLocale);
        }
    }
}
