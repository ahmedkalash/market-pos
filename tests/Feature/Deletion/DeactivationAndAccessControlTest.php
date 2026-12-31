<?php

namespace Tests\Feature\Deletion;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\CashShiftStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentMethod;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseReturnStatus;
use App\Enums\Roles;
use App\Enums\SaleChannel;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SaleReturnStatus;
use App\Exceptions\DeletionException;
use App\Filament\Pages\StoreSettingsPage;
use App\Filament\Resources\Stores\Pages\ListStores;
use App\Filament\Resources\Stores\StoreResource;
use App\Livewire\HeaderCashShiftSwitcher;
use App\Models\Brand;
use App\Models\CashShift;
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
use App\Notifications\NotifyLowStock;
use App\Services\PurchaseInvoiceService;
use App\Services\SafeDeletionService;
use App\Services\SaleInvoiceService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class DeactivationAndAccessControlTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $store;

    private User $companyAdmin;

    private User $storeManager;

    private User $cashier;

    private SafeDeletionService $service;

    protected function setUp(): void
    {
        parent::setUp();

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

        $this->service = SafeDeletionService::make();
    }

    public function test_user_deactivation_blocks_self_last_company_admin_and_open_shift_and_revokes_sessions(): void
    {
        config()->set('session.driver', 'database');
        $this->actingAs($this->companyAdmin);

        // 1. Self-deactivation blocked
        try {
            $this->service->deactivate($this->companyAdmin, $this->companyAdmin);
            $this->fail('Expected DeletionException for self deactivation.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.cannot_deactivate_self'), $e->getMessage());
        }

        // 2. Last active company_admin blocked (even when actor is null)
        try {
            $this->service->deactivate($this->companyAdmin, null);
            $this->fail('Expected DeletionException for last active company admin.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.cannot_deactivate_last_company_admin'), $e->getMessage());
        }

        // 3. Cashier with an open CashShift cannot be deactivated
        $openShift = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'user_id' => $this->cashier->id,
            'status' => CashShiftStatus::Open,
        ]);

        try {
            $this->service->deactivate($this->cashier, $this->companyAdmin);
            $this->fail('Expected DeletionException for user with open shift.');
        } catch (DeletionException $e) {
            $this->assertStringContainsString('1', $e->getMessage());
            $this->assertTrue((bool) $this->cashier->fresh()->is_active);
        }

        // Close the shift -> deactivation succeeds and immediately revokes DB sessions
        $openShift->update(['status' => CashShiftStatus::Closed, 'closed_at' => now()]);

        DB::table('sessions')->insert([
            'id' => 'sess_cashier_active',
            'user_id' => $this->cashier->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => base64_encode('test'),
            'last_activity' => time(),
        ]);

        $this->service->deactivate($this->cashier, $this->companyAdmin);

        $this->assertFalse((bool) $this->cashier->fresh()->is_active);
        $this->assertDatabaseMissing('sessions', ['user_id' => $this->cashier->id]);

        // Panel access is denied
        $panel = Filament::getPanel('app');
        $this->assertFalse($this->cashier->fresh()->canAccessPanel($panel));
    }

    public function test_store_deactivation_blocks_open_shift_allows_draft_invoices_and_revokes_store_user_sessions(): void
    {
        config()->set('session.driver', 'database');
        $this->actingAs($this->companyAdmin);

        // Draft invoice exists on store (must NOT block deactivation)
        SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        // Open shift DOES block store deactivation
        $shift = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'user_id' => $this->cashier->id,
            'status' => CashShiftStatus::Open,
        ]);

        try {
            $this->service->deactivate($this->store, $this->companyAdmin);
            $this->fail('Expected DeletionException when deactivating store with open shift.');
        } catch (DeletionException) {
            $this->assertTrue((bool) $this->store->fresh()->is_active);
        }

        // Close shift -> deactivation succeeds even with draft invoice
        $shift->update(['status' => CashShiftStatus::Closed, 'closed_at' => now()]);

        // Insert active sessions for store cashier AND company admin
        DB::table('sessions')->insert([
            [
                'id' => 'sess_store_cashier',
                'user_id' => $this->cashier->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'PHPUnit',
                'payload' => base64_encode('test'),
                'last_activity' => time(),
            ],
            [
                'id' => 'sess_company_admin',
                'user_id' => $this->companyAdmin->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'PHPUnit',
                'payload' => base64_encode('test'),
                'last_activity' => time(),
            ],
        ]);

        $this->service->deactivate($this->store, $this->companyAdmin);

        $this->assertFalse((bool) $this->store->fresh()->is_active);
        // Store users' sessions are wiped, while company admin's session remains intact
        $this->assertDatabaseMissing('sessions', ['user_id' => $this->cashier->id]);
        $this->assertDatabaseHas('sessions', ['user_id' => $this->companyAdmin->id]);

        // Store-level user cannot access panel while company-level admin still can
        $panel = Filament::getPanel('app');
        $this->assertFalse($this->cashier->fresh()->canAccessPanel($panel));
        $this->assertTrue($this->companyAdmin->fresh()->canAccessPanel($panel));
    }

    public function test_apply_tenant_scopes_middleware_logs_out_deactivated_user_and_deactivated_store_users_including_print_routes(): void
    {
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Finalized,
        ]);

        // 1. Deactivated user hitting print route is logged out and redirected to login with localized error
        $this->cashier->update(['is_active' => false]);
        $this->actingAs($this->cashier);

        $response = $this->get(route('invoice.print', [
            'type' => InvoiceType::SaleInvoice->value,
            'id' => $invoice->id,
            'size' => 'thermal',
        ]));

        $response->assertRedirect(route('filament.app.auth.login'));
        $response->assertSessionHas('error', __('deletion.account_deactivated'));
        $this->assertGuest();

        // 2. Reactivate cashier, deactivate their store -> hitting panel & print route logs them out with store_deactivated
        $this->cashier->update(['is_active' => true]);
        $this->store->update(['is_active' => false]);
        $this->actingAs($this->cashier->fresh());

        $storeResponse = $this->get(route('invoice.print', [
            'type' => InvoiceType::SaleInvoice->value,
            'id' => $invoice->id,
            'size' => 'thermal',
        ]));

        $storeResponse->assertRedirect(route('filament.app.auth.login'));
        $storeResponse->assertSessionHas('error', __('deletion.store_deactivated'));
        $this->assertGuest();
    }

    public function test_sale_and_purchase_finalization_and_header_cash_shift_reject_inactive_store(): void
    {
        $this->actingAs($this->companyAdmin);

        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);
        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);
        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'quantity' => 50,
            'retail_price' => 100,
            'purchase_price' => 60,
        ]);

        // Prepare finalized originals before deactivating store so we can test finalizeReturn too
        $finalSale = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Finalized,
        ]);
        $finalSaleItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $finalSale->id,
            'product_variant_id' => $variant->id,
            'quantity' => 5,
            'unit_price' => 100,
            'line_total' => 500,
        ]);

        $finalPurchase = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'invoice_number' => 'PI-ORIG-1',
            'status' => PurchaseInvoiceStatus::Finalized,
            'received_at' => now(),
        ]);
        $finalPurchaseItem = PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $finalPurchase->id,
            'product_variant_id' => $variant->id,
            'quantity' => 5,
            'unit_cost' => 60,
            'subtotal' => 300,
            'line_total' => 300,
        ]);

        // Draft documents to attempt finalizing after store deactivation
        $draftSale = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $draftSale->id,
            'product_variant_id' => $variant->id,
            'quantity' => 1,
            'unit_price' => 100,
            'line_total' => 100,
        ]);

        $draftSaleReturn = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $finalSale->id,
            'status' => SaleReturnStatus::Draft,
            'refund_method' => PaymentMethod::Card,
        ]);
        SaleReturnInvoiceItem::factory()->create([
            'sale_return_invoice_id' => $draftSaleReturn->id,
            'original_item_id' => $finalSaleItem->id,
            'product_variant_id' => $variant->id,
            'quantity' => 1,
            'unit_price' => 100,
            'effective_unit_refund' => 100,
            'item_refund_total' => 100,
        ]);

        $draftPurchase = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'invoice_number' => 'PI-DRAFT-INACT',
            'status' => PurchaseInvoiceStatus::Draft,
            'received_at' => now(),
        ]);
        PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $draftPurchase->id,
            'product_variant_id' => $variant->id,
            'quantity' => 2,
            'unit_cost' => 60,
            'subtotal' => 120,
            'line_total' => 120,
        ]);

        $draftPurchaseReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $finalPurchase->id,
            'return_number' => 'PR-DRAFT-INACT',
            'return_reason' => 'Damaged items',
            'status' => PurchaseReturnStatus::Draft,
            'returned_at' => now(),
        ]);
        PurchaseReturnItem::create([
            'purchase_return_id' => $draftPurchaseReturn->id,
            'original_item_id' => $finalPurchaseItem->id,
            'product_variant_id' => $variant->id,
            'quantity' => 1,
            'unit_cost' => 60,
            'effective_unit_refund' => 60,
            'subtotal' => 60,
            'line_total' => 60,
        ]);

        // Deactivate the store
        $this->store->update(['is_active' => false]);

        $saleService = SaleInvoiceService::make();
        $purchaseService = PurchaseInvoiceService::make();

        try {
            $saleService->finalize($draftSale, SaleChannel::BackOffice, $this->companyAdmin->id);
            $this->fail('Expected DeletionException finalizing sale invoice on inactive store.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.inactive_store_operation_not_allowed'), $e->getMessage());
        }

        try {
            $saleService->finalizeReturn($draftSaleReturn, $this->companyAdmin->id);
            $this->fail('Expected DeletionException finalizing sale return on inactive store.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.inactive_store_operation_not_allowed'), $e->getMessage());
        }

        try {
            $purchaseService->finalize($draftPurchase);
            $this->fail('Expected DeletionException finalizing purchase invoice on inactive store.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.inactive_store_operation_not_allowed'), $e->getMessage());
        }

        try {
            $purchaseService->finalizeReturn($draftPurchaseReturn, $this->companyAdmin->id);
            $this->fail('Expected DeletionException finalizing purchase return on inactive store.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.inactive_store_operation_not_allowed'), $e->getMessage());
        }

        // HeaderCashShiftSwitcher must also refuse opening a shift on an inactive store
        Livewire::test(HeaderCashShiftSwitcher::class)
            ->callAction('openShift', data: [
                'store_id' => $this->store->id,
                'opening_float' => 100,
            ]);

        $this->assertDatabaseCount('cash_shifts', 0);
    }

    public function test_low_stock_observer_skips_inactive_variants_products_stores_and_inactive_recipients(): void
    {
        Notification::fake();

        $inactiveAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => false,
        ]);
        $inactiveAdmin->assignRole(Roles::COMPANY_ADMIN->value);

        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);
        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);

        // 1. Inactive variant crossing threshold must NOT send alert
        $inactiveVariant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'quantity' => 10,
            'low_stock_threshold' => 5,
            'low_stock_alert_fired' => false,
            'is_active' => false,
        ]);
        $inactiveVariant->update(['quantity' => 2]);
        Notification::assertNothingSent();

        // 2. Active variant crossing threshold notifies ONLY active managers/admins (NOT inactiveAdmin)
        $activeVariant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'quantity' => 10,
            'low_stock_threshold' => 5,
            'low_stock_alert_fired' => false,
            'is_active' => true,
        ]);
        $activeVariant->update(['quantity' => 3]);

        Notification::assertSentTo($this->companyAdmin, NotifyLowStock::class);
        Notification::assertSentTo($this->storeManager, NotifyLowStock::class);
        Notification::assertNotSentTo($inactiveAdmin, NotifyLowStock::class);
    }

    public function test_store_manager_cannot_deactivate_their_own_store_via_store_settings_page(): void
    {
        $this->actingAs($this->storeManager);

        Livewire::test(StoreSettingsPage::class)
            ->assertFormFieldIsHidden('is_active')
            ->set('data.is_active', false)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue((bool) $this->store->fresh()->is_active);
    }

    public function test_assert_store_is_active_allows_active_store_and_rejects_inactive_or_missing_store(): void
    {
        $this->actingAs($this->companyAdmin);

        $service = SafeDeletionService::make();

        // Active store succeeds without throwing
        $service->assertStoreIsActive($this->store->id);

        // Inactive store throws DeletionException
        $this->store->update(['is_active' => false]);

        try {
            $service->assertStoreIsActive($this->store->id);
            $this->fail('Expected DeletionException for inactive store.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.inactive_store_operation_not_allowed'), $e->getMessage());
        }

        // Missing store ID throws DeletionException
        try {
            $service->assertStoreIsActive(999_999);
            $this->fail('Expected DeletionException for missing store.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.inactive_store_operation_not_allowed'), $e->getMessage());
        }
    }

    public function test_last_company_admin_protection_reads_fresh_database_roles_even_when_relation_cache_is_stale(): void
    {
        $secondAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $secondAdmin->assignRole(Roles::COMPANY_ADMIN->value);

        // Preload in-memory relation caches on both admin instances
        $this->companyAdmin->load('roles');
        $secondAdmin->load('roles');

        // Subcase 1: Demote $secondAdmin in DB via a fresh model while keeping the stale $secondAdmin instance
        User::findOrFail($secondAdmin->id)->syncRoles([Roles::ACCOUNTANT->value]);

        // Must succeed even though stale $secondAdmin->roles still contains company_admin
        $this->service->assertCanDeactivateUser($secondAdmin, $this->companyAdmin);
        $this->service->assertCanChangeUserRole($secondAdmin, Roles::ACCOUNTANT->value, $this->companyAdmin);

        // Demotion must also be reflected in countActiveCompanyAdmins() when checking $this->companyAdmin
        $companyAdminCheck = $this->service->check($this->companyAdmin);
        $this->assertFalse($companyAdminCheck->canDelete);
        $this->assertTrue($companyAdminCheck->hasBlocker('last_company_admin'));

        // Subcase 2: Promote a non-admin in DB to become the sole active admin while its in-memory roles are stale
        $promotedUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $promotedUser->assignRole(Roles::ACCOUNTANT->value);
        $promotedUser->load('roles');

        User::findOrFail($promotedUser->id)->syncRoles([Roles::COMPANY_ADMIN->value]);
        User::findOrFail($this->companyAdmin->id)->syncRoles([Roles::ACCOUNTANT->value]);

        // Even though stale $promotedUser->roles still contains only accountant, DB truth protects it
        $promotedCheck = $this->service->check($promotedUser);
        $this->assertFalse($promotedCheck->canDelete);
        $this->assertTrue($promotedCheck->hasBlocker('last_company_admin'));

        try {
            $this->service->assertCanDeactivateUser($promotedUser);
            $this->fail('Expected DeletionException when deactivating promoted sole active company admin with stale roles cache.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.cannot_deactivate_last_company_admin'), $e->getMessage());
        }

        try {
            $this->service->assertCanChangeUserRole($promotedUser, Roles::ACCOUNTANT->value);
            $this->fail('Expected DeletionException when demoting promoted sole active company admin with stale roles cache.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.cannot_deactivate_last_company_admin'), $e->getMessage());
        }
    }

    public function test_spatie_team_role_queries_stay_isolated_across_companies_in_service_and_stores_table(): void
    {
        $companyB = Company::factory()->create(['is_active' => true]);
        app(CreateDefaultCompanyRolesAction::class)->execute($companyB);

        setPermissionsTeamId($companyB->id);

        $storeB = Store::factory()->create([
            'company_id' => $companyB->id,
            'is_active' => true,
        ]);

        $adminB = User::factory()->create([
            'company_id' => $companyB->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $adminB->assignRole(Roles::COMPANY_ADMIN->value);

        $managerB = User::factory()->create([
            'company_id' => $companyB->id,
            'store_id' => $storeB->id,
            'name' => 'Company B Branch Manager',
            'is_active' => true,
        ]);
        $managerB->assignRole(Roles::STORE_MANAGER->value);

        $this->storeManager->update(['name' => 'Company A Branch Manager']);

        // Switch back to Company A
        setPermissionsTeamId($this->company->id);
        $this->actingAs($this->companyAdmin);

        // 1. Service isolation: Company B's active admin must NOT count toward Company A's active admin count
        $check = $this->service->check($this->companyAdmin);
        $this->assertFalse($check->canDelete);
        $this->assertTrue($check->hasBlocker('last_company_admin'));

        try {
            $this->service->assertCanDeactivateUser($this->companyAdmin);
            $this->fail('Expected DeletionException when deactivating Company A sole active admin despite Company B having an admin.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.cannot_deactivate_last_company_admin'), $e->getMessage());
        }

        try {
            $this->service->assertCanChangeUserRole($this->companyAdmin, Roles::ACCOUNTANT->value);
            $this->fail('Expected DeletionException when demoting Company A sole active admin despite Company B having an admin.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.cannot_deactivate_last_company_admin'), $e->getMessage());
        }

        // 2. Filament ListStores (StoresTable) isolation
        Livewire::test(ListStores::class)
            ->assertCanSeeTableRecords([$this->store])
            ->assertCanNotSeeTableRecords([$storeB])
            ->assertSee('Company A Branch Manager')
            ->assertDontSee('Company B Branch Manager');

        // 3. Real HTTP middleware verification (ApplyTenantScopes restores team ID from null)
        setPermissionsTeamId(null);

        $this->get(StoreResource::getUrl())
            ->assertSuccessful()
            ->assertSee('Company A Branch Manager')
            ->assertDontSee('Company B Branch Manager');

        $this->assertSame($this->company->id, getPermissionsTeamId());
    }

    public function test_protects_shared_entity_active_status_for_store_level_users_across_brand_customer_and_vendor(): void
    {
        // 1. Store-level user cannot create inactive shared entities or deactivate them via update()
        $this->actingAs($this->storeManager);

        $brand = Brand::create([
            'company_id' => $this->company->id,
            'name_ar' => 'علامة نشطة',
            'name_en' => 'Active Brand',
            'is_active' => false,
        ]);
        $customer = Customer::factory()->create([
            'company_id' => $this->company->id,
            'name' => 'Active Customer',
            'is_active' => false,
        ]);
        $vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Active Vendor',
            'is_active' => false,
        ]);

        $this->assertTrue($brand->fresh()->is_active);
        $this->assertTrue($customer->fresh()->is_active);
        $this->assertTrue($vendor->fresh()->is_active);

        $brand->update(['name_ar' => 'علامة معدلة', 'is_active' => false]);
        $customer->update(['name' => 'Updated Customer', 'is_active' => false]);
        $vendor->update(['name' => 'Updated Vendor', 'is_active' => false]);

        $this->assertSame('علامة معدلة', $brand->fresh()->name_ar);
        $this->assertTrue($brand->fresh()->is_active);
        $this->assertSame('Updated Customer', $customer->fresh()->name);
        $this->assertTrue($customer->fresh()->is_active);
        $this->assertSame('Updated Vendor', $vendor->fresh()->name);
        $this->assertTrue($vendor->fresh()->is_active);

        // 2. Company-level user CAN create inactive shared entities
        $this->actingAs($this->companyAdmin);

        $inactiveBrand = Brand::create([
            'company_id' => $this->company->id,
            'name_ar' => 'علامة متوقفة',
            'name_en' => 'Inactive Brand',
            'is_active' => false,
        ]);
        $inactiveCustomer = Customer::factory()->create([
            'company_id' => $this->company->id,
            'name' => 'Inactive Customer',
            'is_active' => false,
        ]);
        $inactiveVendor = Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Inactive Vendor',
            'is_active' => false,
        ]);

        $this->assertFalse($inactiveBrand->fresh()->is_active);
        $this->assertFalse($inactiveCustomer->fresh()->is_active);
        $this->assertFalse($inactiveVendor->fresh()->is_active);

        // 3. Store-level user cannot re-activate inactive shared entities via update(), while normal edits still persist
        $this->actingAs($this->storeManager);

        $inactiveBrand->update(['name_ar' => 'علامة متوقفة معدلة', 'is_active' => true]);
        $inactiveCustomer->update(['name' => 'Inactive Customer Edited', 'is_active' => true]);
        $inactiveVendor->update(['name' => 'Inactive Vendor Edited', 'is_active' => true]);

        $this->assertSame('علامة متوقفة معدلة', $inactiveBrand->fresh()->name_ar);
        $this->assertFalse($inactiveBrand->fresh()->is_active);
        $this->assertSame('Inactive Customer Edited', $inactiveCustomer->fresh()->name);
        $this->assertFalse($inactiveCustomer->fresh()->is_active);
        $this->assertSame('Inactive Vendor Edited', $inactiveVendor->fresh()->name);
        $this->assertFalse($inactiveVendor->fresh()->is_active);

        // 4. Company-level user CAN toggle is_active freely (false -> true -> false)
        $this->actingAs($this->companyAdmin);

        $inactiveBrand->update(['is_active' => true]);
        $inactiveCustomer->update(['is_active' => true]);
        $inactiveVendor->update(['is_active' => true]);

        $this->assertTrue($inactiveBrand->fresh()->is_active);
        $this->assertTrue($inactiveCustomer->fresh()->is_active);
        $this->assertTrue($inactiveVendor->fresh()->is_active);

        $inactiveBrand->update(['is_active' => false]);
        $inactiveCustomer->update(['is_active' => false]);
        $inactiveVendor->update(['is_active' => false]);

        $this->assertFalse($inactiveBrand->fresh()->is_active);
        $this->assertFalse($inactiveCustomer->fresh()->is_active);
        $this->assertFalse($inactiveVendor->fresh()->is_active);

        // 5. Unauthenticated context (seeders/factories/CLI) is unaffected
        auth()->logout();

        $cliBrand = Brand::create([
            'company_id' => $this->company->id,
            'name_ar' => 'علامة سطر الأوامر',
            'name_en' => 'CLI Brand',
            'is_active' => false,
        ]);
        $cliCustomer = Customer::factory()->create([
            'company_id' => $this->company->id,
            'name' => 'CLI Customer',
            'is_active' => false,
        ]);
        $cliVendor = Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'CLI Vendor',
            'is_active' => false,
        ]);

        $this->assertFalse($cliBrand->fresh()->is_active);
        $this->assertFalse($cliCustomer->fresh()->is_active);
        $this->assertFalse($cliVendor->fresh()->is_active);
    }
}
