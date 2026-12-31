<?php

namespace Tests\Feature\Deletion;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Contracts\CompanyWideSharedEntity;
use App\Enums\MovementDirection;
use App\Enums\MovementType;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\Roles;
use App\Enums\SaleInvoiceStatus;
use App\Exceptions\DeletionException;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\InvoiceExtraItemPreset;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceItem;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Vendor;
use App\Services\SafeDeletionService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SafeDeletionServiceTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $storeA;

    private Store $storeB;

    private User $companyAdmin;

    private User $storeManagerA;

    private SafeDeletionService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        setPermissionsTeamId($this->company->id);

        $this->storeA = Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);
        $this->storeB = Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);

        $this->companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->companyAdmin->assignRole(Roles::COMPANY_ADMIN->value);

        $this->storeManagerA = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $this->storeManagerA->assignRole(Roles::STORE_MANAGER->value);

        $this->service = SafeDeletionService::make();
    }

    public function test_empty_auto_seeded_store_deletes_cleanly_and_purges_category_spatie_media(): void
    {
        $this->actingAs($this->companyAdmin);

        $emptyStore = Store::factory()->create([
            'company_id' => $this->company->id,
            'is_active' => true,
        ]);

        // Auto-seeded UOM/Attributes exist on store creation and must NOT block deletion
        $this->assertGreaterThan(0, UnitOfMeasure::query()->where('store_id', $emptyStore->id)->count());

        // Add an unused category with Spatie Media image + a store image
        $category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $emptyStore->id,
        ]);
        $categoryMedia = $category->addMedia(UploadedFile::fake()->image('cat.jpg'))->toMediaCollection('image');
        $storeMedia = $emptyStore->addMedia(UploadedFile::fake()->image('store.jpg'))->toMediaCollection('images');

        Storage::disk('public')->assertExists($categoryMedia->id.'/cat.jpg');
        Storage::disk('public')->assertExists($storeMedia->id.'/store.jpg');

        $result = $this->service->check($emptyStore, $this->companyAdmin);
        $this->assertTrue($result->canDelete);

        $this->service->delete($emptyStore, $this->companyAdmin);

        $this->assertDatabaseMissing('stores', ['id' => $emptyStore->id]);
        $this->assertDatabaseMissing('product_categories', ['id' => $category->id]);
        Storage::disk('public')->assertMissing($categoryMedia->id.'/cat.jpg');
        Storage::disk('public')->assertMissing($storeMedia->id.'/store.jpg');
    }

    public function test_store_with_operational_records_is_blocked_and_media_survives_intact(): void
    {
        $this->actingAs($this->companyAdmin);

        $storeMedia = $this->storeA->addMedia(UploadedFile::fake()->image('branch.jpg'))->toMediaCollection('images');
        Storage::disk('public')->assertExists($storeMedia->id.'/branch.jpg');

        // storeA already has storeManagerA; also add a product
        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
        ]);

        $check = $this->service->check($this->storeA, $this->companyAdmin);
        $this->assertFalse($check->canDelete);
        $this->assertTrue($check->canDeactivate);
        $this->assertSame(1, $check->blockers['users']);
        $this->assertSame(1, $check->blockers['products']);

        try {
            $this->service->delete($this->storeA, $this->companyAdmin);
            $this->fail('Expected DeletionException for referenced Store.');
        } catch (DeletionException $e) {
            $this->assertStringContainsString(__('deletion.deactivate_instead_hint'), $e->getMessage());
        }

        // Store, product, and physical Spatie Media file must remain completely untouched
        $this->assertDatabaseHas('stores', ['id' => $this->storeA->id]);
        $this->assertDatabaseHas('products', ['id' => $product->id]);
        Storage::disk('public')->assertExists($storeMedia->id.'/branch.jpg');
    }

    public function test_unused_user_deletes_cleanly_and_cleans_up_sessions_notifications_and_roles(): void
    {
        config()->set('session.driver', 'database');
        $this->actingAs($this->companyAdmin);

        $unusedUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $unusedUser->assignRole(Roles::CASHIER->value);

        DB::table('sessions')->insert([
            'id' => 'sess_unused_user_1',
            'user_id' => $unusedUser->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => base64_encode('test'),
            'last_activity' => time(),
        ]);

        DB::table('notifications')->insert([
            'id' => (string) str()->uuid(),
            'type' => 'App\\Notifications\\NotifyLowStock',
            'notifiable_type' => User::class,
            'notifiable_id' => $unusedUser->id,
            'data' => json_encode(['message' => 'test']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->service->delete($unusedUser, $this->companyAdmin);

        $this->assertDatabaseMissing('users', ['id' => $unusedUser->id]);
        $this->assertDatabaseMissing('sessions', ['user_id' => $unusedUser->id]);
        $this->assertDatabaseMissing('notifications', ['notifiable_id' => $unusedUser->id, 'notifiable_type' => User::class]);
        $this->assertDatabaseMissing('model_has_roles', ['model_id' => $unusedUser->id, 'model_type' => User::class]);
    }

    public function test_user_deletion_blocks_self_last_company_admin_and_transferred_user_with_sibling_store_history_preserving_avatar(): void
    {
        $this->actingAs($this->companyAdmin);

        // 1. Self-delete blocked
        $selfCheck = $this->service->check($this->companyAdmin, $this->companyAdmin);
        $this->assertFalse($selfCheck->canDelete);
        $this->assertTrue($selfCheck->hasBlocker('self_account'));

        // 2. Last active company_admin blocked even when actor is null
        $lastAdminCheck = $this->service->check($this->companyAdmin, null);
        $this->assertFalse($lastAdminCheck->canDelete);
        $this->assertTrue($lastAdminCheck->hasBlocker('last_company_admin'));

        // 3. Transferred user: created a sale invoice in Store B, then transferred to Store A
        $transferredUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $transferredUser->assignRole(Roles::CASHIER->value);

        $avatar = $transferredUser->addMedia(UploadedFile::fake()->image('avatar.jpg'))->toMediaCollection('avatar');
        Storage::disk('public')->assertExists($avatar->id.'/avatar.jpg');

        SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'created_by' => $transferredUser->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        // Even when Store A manager tries to delete the transferred user (Store A scope active),
        // cross-store history in Store B MUST still be detected and block deletion BEFORE Spatie deletes avatar!
        $this->actingAs($this->storeManagerA);

        try {
            $this->service->delete($transferredUser, $this->storeManagerA);
            $this->fail('Expected DeletionException for user with history in sibling store.');
        } catch (DeletionException $e) {
            $this->assertNotNull($e->checkResult);
            $this->assertSame(1, $e->checkResult->blockers['sale_invoices']);
        }

        $this->assertDatabaseHas('users', ['id' => $transferredUser->id]);
        Storage::disk('public')->assertExists($avatar->id.'/avatar.jpg');
    }

    public function test_product_and_variant_deletion_blocks_on_stock_movements_and_invoice_items_and_allows_unused(): void
    {
        $this->actingAs($this->companyAdmin);

        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
        ]);

        $unusedProduct = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
        ]);
        $unusedVariant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $unusedProduct->id,
            'uom_id' => $uom->id,
            'quantity' => 0,
        ]);

        // Unused variant deletes cleanly
        $this->service->delete($unusedVariant, $this->companyAdmin);
        $this->assertDatabaseMissing('product_variants', ['id' => $unusedVariant->id]);

        // Unused product deletes cleanly
        $this->service->delete($unusedProduct, $this->companyAdmin);
        $this->assertDatabaseMissing('products', ['id' => $unusedProduct->id]);

        // Product with non-zero stock variant + inventory movement + sale invoice item is blocked
        $usedProduct = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
        ]);
        $usedVariant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $usedProduct->id,
            'uom_id' => $uom->id,
            'quantity' => 5,
        ]);

        InventoryMovement::create([
            'company_id' => $this->company->id,
            'variant_id' => $usedVariant->id,
            'store_id' => $this->storeA->id,
            'user_id' => $this->companyAdmin->id,
            'type' => MovementType::OpeningStock,
            'quantity' => 5,
            'direction' => MovementDirection::In,
            'created_at' => now(),
        ]);

        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $usedVariant->id,
            'quantity' => 1,
        ]);

        $variantCheck = $this->service->check($usedVariant, $this->companyAdmin);
        $this->assertFalse($variantCheck->canDelete);
        $this->assertSame(1, $variantCheck->blockers['non_zero_stock']);
        $this->assertSame(1, $variantCheck->blockers['inventory_movements']);
        $this->assertSame(1, $variantCheck->blockers['sale_invoice_items']);

        $productCheck = $this->service->check($usedProduct, $this->companyAdmin);
        $this->assertFalse($productCheck->canDelete);
        $this->assertSame(1, $productCheck->blockers['non_zero_stock']);
        $this->assertSame(1, $productCheck->blockers['inventory_movements']);
        $this->assertSame(1, $productCheck->blockers['sale_invoice_items']);

        $this->expectException(DeletionException::class);
        $this->service->delete($usedProduct, $this->companyAdmin);
    }

    public function test_shared_entities_customer_vendor_brand_block_store_level_actor_and_block_cross_store_references(): void
    {
        $customer = Customer::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);
        $vendor = Vendor::create(['company_id' => $this->company->id, 'name' => 'Acme Supply', 'is_active' => true]);
        $brand = Brand::create(['company_id' => $this->company->id, 'name_ar' => 'سوني', 'name_en' => 'Sony', 'is_active' => true]);

        // Even if a store-level user is granted a custom role with delete_* permissions,
        // SafeDeletionService strictly rejects store-level deletion AND deactivation of Brand/Vendor/Customer.
        $this->actingAs($this->storeManagerA);

        $this->assertFalse($this->service->isCompanyWideSharedEntity($this->storeA));

        foreach ([$customer, $vendor, $brand] as $entity) {
            $this->assertInstanceOf(CompanyWideSharedEntity::class, $entity);
            /** @var Customer|Vendor|Brand $entity */
            $this->assertTrue($this->service->isCompanyWideSharedEntity($entity));

            $check = $this->service->check($entity, $this->storeManagerA);
            $this->assertFalse($check->canDelete);
            $this->assertTrue($check->hasBlocker('unauthorized'));

            try {
                $this->service->delete($entity, $this->storeManagerA);
                $this->fail('Store-level user must not delete shared entity '.$entity::class);
            } catch (DeletionException) {
                $this->assertDatabaseHas($entity->getTable(), ['id' => $entity->id]);
            }

            try {
                $this->service->deactivate($entity, $this->storeManagerA);
                $this->fail('Store-level user must not deactivate shared entity '.$entity::class);
            } catch (DeletionException) {
                $this->assertTrue((bool) $entity->fresh()->is_active);
            }

            try {
                $this->service->activate($entity, $this->storeManagerA);
                $this->fail('Store-level user must not activate shared entity '.$entity::class);
            } catch (DeletionException) {
                $this->assertTrue((bool) $entity->fresh()->is_active);
            }
        }

        // Now attach references in Store B and test Company Admin gets blocked cleanly
        $this->actingAs($this->companyAdmin);

        SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'customer_id' => $customer->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'vendor_id' => $vendor->id,
            'invoice_number' => 'PI-REF-1',
            'status' => PurchaseInvoiceStatus::Draft,
            'received_at' => now(),
        ]);
        Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'brand_id' => $brand->id,
        ]);

        $this->assertFalse($this->service->check($customer, $this->companyAdmin)->canDelete);
        $this->assertFalse($this->service->check($vendor, $this->companyAdmin)->canDelete);
        $this->assertFalse($this->service->check($brand, $this->companyAdmin)->canDelete);

        // Unused shared entities delete cleanly for Company Admin
        $unusedCustomer = Customer::factory()->create(['company_id' => $this->company->id]);
        $unusedVendor = Vendor::create(['company_id' => $this->company->id, 'name' => 'Unused Vendor', 'is_active' => true]);
        $unusedBrand = Brand::create(['company_id' => $this->company->id, 'name_ar' => 'غير مستخدم', 'name_en' => 'Unused', 'is_active' => true]);

        $this->service->delete($unusedCustomer, $this->companyAdmin);
        $this->service->delete($unusedVendor, $this->companyAdmin);
        $this->service->delete($unusedBrand, $this->companyAdmin);

        $this->assertDatabaseMissing('customers', ['id' => $unusedCustomer->id]);
        $this->assertDatabaseMissing('vendors', ['id' => $unusedVendor->id]);
        $this->assertDatabaseMissing('brands', ['id' => $unusedBrand->id]);
    }

    public function test_catalog_metadata_category_attribute_uom_shipping_destination_role_and_preset_rules(): void
    {
        $this->actingAs($this->companyAdmin);

        // 1. ProductCategory with child category or product is blocked and preserves Spatie image
        $parentCategory = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
        ]);
        $catMedia = $parentCategory->addMedia(UploadedFile::fake()->image('parent.jpg'))->toMediaCollection('image');
        $childCategory = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'parent_id' => $parentCategory->id,
        ]);

        $catCheck = $this->service->check($parentCategory, $this->companyAdmin);
        $this->assertFalse($catCheck->canDelete);
        $this->assertSame(1, $catCheck->blockers['child_categories']);

        try {
            $this->service->delete($parentCategory, $this->companyAdmin);
            $this->fail('Expected DeletionException for parent category.');
        } catch (DeletionException) {
            Storage::disk('public')->assertExists($catMedia->id.'/parent.jpg');
        }

        // Delete unused child, then parent becomes deletable
        $this->service->delete($childCategory, $this->companyAdmin);
        $this->service->delete($parentCategory, $this->companyAdmin);
        $this->assertDatabaseMissing('product_categories', ['id' => $parentCategory->id]);
        Storage::disk('public')->assertMissing($catMedia->id.'/parent.jpg');

        // 2. UnitOfMeasure blocked while referenced by variant
        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
        ]);
        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
        ]);
        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'quantity' => 0,
        ]);
        $this->assertFalse($this->service->check($uom, $this->companyAdmin)->canDelete);

        // 3. Attribute blocked while referenced in variant_attribute_value
        $attribute = Attribute::create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_ar' => 'اللون',
            'name_en' => 'Color',
        ]);
        $attrValue = AttributeValue::create([
            'attribute_id' => $attribute->id,
            'value_ar' => 'أحمر',
            'value_en' => 'Red',
        ]);
        $variant->attributeValues()->attach($attrValue->id);
        $this->assertFalse($this->service->check($attribute, $this->companyAdmin)->canDelete);

        // 4. ShippingDestination blocked when referenced by SaleInvoice, allowed when unused
        $usedDest = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name' => 'Giza',
            'cost' => 30.00,
        ]);
        $unusedDest = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name' => 'Alexandria',
            'cost' => 50.00,
        ]);
        SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'shipping_destination_id' => $usedDest->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        $this->assertFalse($this->service->check($usedDest, $this->companyAdmin)->canDelete);
        $this->service->delete($unusedDest, $this->companyAdmin);
        $this->assertDatabaseMissing('shipping_destinations', ['id' => $unusedDest->id]);

        // 5. Role: standard role blocked; assigned custom role blocked; unassigned custom role allowed
        $standardRole = Role::query()->where('company_id', $this->company->id)->where('name', Roles::CASHIER->value)->firstOrFail();
        $this->assertFalse($this->service->check($standardRole, $this->companyAdmin)->canDelete);

        $customRole = Role::create([
            'name' => 'custom_auditor',
            'company_id' => $this->company->id,
            'guard_name' => 'web',
        ]);
        $assignedUser = User::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $assignedUser->assignRole($customRole);
        $this->assertFalse($this->service->check($customRole, $this->companyAdmin)->canDelete);

        $assignedUser->removeRole($customRole);
        $this->service->delete($customRole, $this->companyAdmin);
        $this->assertDatabaseMissing('roles', ['id' => $customRole->id]);

        // 6. InvoiceExtraItemPreset is always deletable
        $preset = InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
        ]);
        $this->service->delete($preset, $this->companyAdmin);
        $this->assertDatabaseMissing('invoice_extra_item_presets', ['id' => $preset->id]);
    }

    public function test_database_level_on_delete_restrict_constraints_block_raw_sql_deletes(): void
    {
        // 1. stores <- users.store_id is RESTRICT (cannot silently set users.store_id = null)
        try {
            DB::table('stores')->where('id', $this->storeA->id)->delete();
            $this->fail('Expected MySQL RESTRICT violation deleting store with users.');
        } catch (QueryException $e) {
            $this->assertSame(1451, (int) ($e->errorInfo[1] ?? 0));
        }

        // 2. product_variants <- inventory_movements.variant_id is RESTRICT
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeB->id]);
        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeB->id]);
        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
        ]);
        InventoryMovement::create([
            'company_id' => $this->company->id,
            'variant_id' => $variant->id,
            'store_id' => $this->storeB->id,
            'user_id' => $this->companyAdmin->id,
            'type' => MovementType::OpeningStock,
            'quantity' => 10,
            'direction' => MovementDirection::In,
            'created_at' => now(),
        ]);

        try {
            DB::table('product_variants')->where('id', $variant->id)->delete();
            $this->fail('Expected MySQL RESTRICT violation deleting variant with inventory movements.');
        } catch (QueryException $e) {
            $this->assertSame(1451, (int) ($e->errorInfo[1] ?? 0));
        }

        // 3. customers <- sale_invoices.customer_id is RESTRICT
        $customer = Customer::factory()->create(['company_id' => $this->company->id]);
        SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'customer_id' => $customer->id,
            'created_by' => $this->storeManagerA->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        try {
            DB::table('customers')->where('id', $customer->id)->delete();
            $this->fail('Expected MySQL RESTRICT violation deleting customer with sale invoice.');
        } catch (QueryException $e) {
            $this->assertSame(1451, (int) ($e->errorInfo[1] ?? 0));
        }

        // 4. vendors <- purchase_invoices.vendor_id is RESTRICT
        $vendor = Vendor::create(['company_id' => $this->company->id, 'name' => 'Vendor Lock', 'is_active' => true]);
        PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'vendor_id' => $vendor->id,
            'invoice_number' => 'PI-LOCK-1',
            'status' => PurchaseInvoiceStatus::Draft,
            'received_at' => now(),
        ]);

        try {
            DB::table('vendors')->where('id', $vendor->id)->delete();
            $this->fail('Expected MySQL RESTRICT violation deleting vendor with purchase invoice.');
        } catch (QueryException $e) {
            $this->assertSame(1451, (int) ($e->errorInfo[1] ?? 0));
        }

        // 5. users <- sale_invoices.created_by is RESTRICT
        try {
            DB::table('users')->where('id', $this->storeManagerA->id)->delete();
            $this->fail('Expected MySQL RESTRICT violation deleting user referenced by sale_invoices.created_by.');
        } catch (QueryException $e) {
            $this->assertSame(1451, (int) ($e->errorInfo[1] ?? 0));
        }

        // 6. stores <- products.store_id is RESTRICT
        try {
            DB::table('stores')->where('id', $this->storeB->id)->delete();
            $this->fail('Expected MySQL RESTRICT violation deleting store with operational data.');
        } catch (QueryException $e) {
            $this->assertSame(1451, (int) ($e->errorInfo[1] ?? 0));
        }
    }

    public function test_delete_is_idempotent_when_called_twice_on_an_already_deleted_record(): void
    {
        $this->actingAs($this->companyAdmin);

        $preset = InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
        ]);

        $this->service->delete($preset, $this->companyAdmin);
        $this->service->delete($preset, $this->companyAdmin);

        $this->assertDatabaseMissing('invoice_extra_item_presets', ['id' => $preset->id]);
    }

    public function test_store_level_actor_cannot_delete_custom_role_and_check_blocks_finalized_document_items(): void
    {
        $customRole = Role::create([
            'name' => 'custom_store_blocked_role',
            'company_id' => $this->company->id,
            'guard_name' => 'web',
        ]);

        // Store-level actor is blocked from deleting roles at the service layer
        $this->actingAs($this->storeManagerA);
        $roleCheck = $this->service->check($customRole, $this->storeManagerA);
        $this->assertFalse($roleCheck->canDelete);
        $this->assertTrue($roleCheck->hasBlocker('unauthorized'));

        try {
            $this->service->delete($customRole, $this->storeManagerA);
            $this->fail('Expected DeletionException when store-level actor tries to delete a Role.');
        } catch (DeletionException) {
            $this->assertDatabaseHas('roles', ['id' => $customRole->id]);
        }

        // check() on finalized document item returns blocked (not allowed)
        $this->actingAs($this->companyAdmin);
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
        ]);

        $finalInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'status' => SaleInvoiceStatus::Finalized,
        ]);
        $finalItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $finalInvoice->id,
            'product_variant_id' => $variant->id,
        ]);

        $itemCheck = $this->service->check($finalItem, $this->companyAdmin);
        $this->assertFalse($itemCheck->canDelete);
        $this->assertTrue($itemCheck->hasBlocker('finalized_document'));

        // BelongsToStore::creating must not leak Company A's store_id onto a Company B user
        $this->actingAs($this->storeManagerA);
        $otherCompany = Company::factory()->create(['is_active' => true]);
        $otherAdmin = User::factory()->create([
            'company_id' => $otherCompany->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->assertNull($otherAdmin->fresh()->store_id);
        $this->assertTrue($otherAdmin->fresh()->isCompanyLevel());
    }

    public function test_actor_scope_blocks_cross_store_and_cross_company_operations_even_without_authenticated_session(): void
    {
        // Create records in Store B (same company) and in Company B (foreign tenant)
        $uomB = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeB->id]);
        $productB = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'is_active' => true,
        ]);
        $variantB = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'product_id' => $productB->id,
            'uom_id' => $uomB->id,
            'quantity' => 0,
        ]);
        $draftInvoiceB = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        $draftItemB = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $draftInvoiceB->id,
            'product_variant_id' => $variantB->id,
        ]);
        $storeBUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'is_active' => true,
        ]);

        $otherCompany = Company::factory()->create(['is_active' => true]);
        $otherStore = Store::factory()->create(['company_id' => $otherCompany->id, 'is_active' => true]);
        $otherUser = User::factory()->create([
            'company_id' => $otherCompany->id,
            'store_id' => $otherStore->id,
            'is_active' => true,
        ]);
        $otherProduct = Product::factory()->create([
            'company_id' => $otherCompany->id,
            'store_id' => $otherStore->id,
            'is_active' => true,
        ]);
        $otherCustomer = Customer::factory()->create(['company_id' => $otherCompany->id, 'is_active' => true]);

        // Ensure no user is authenticated (simulates queue job / CLI / direct service call)
        auth()->logout();

        // 1. Store A manager cannot check, delete, deactivate, or activate Store B's product or draft invoice item
        foreach ([$productB, $draftItemB] as $foreignStoreRecord) {
            $check = $this->service->check($foreignStoreRecord, $this->storeManagerA);
            $this->assertFalse($check->canDelete);
            $this->assertTrue($check->hasBlocker('unauthorized'));

            try {
                $this->service->delete($foreignStoreRecord, $this->storeManagerA);
                $this->fail('Store A actor must not delete Store B record '.$foreignStoreRecord::class);
            } catch (DeletionException $e) {
                $this->assertSame(__('deletion.unauthorized_management'), $e->getMessage());
                $this->assertDatabaseHas($foreignStoreRecord->getTable(), ['id' => $foreignStoreRecord->id]);
            }
        }

        try {
            $this->service->deactivate($productB, $this->storeManagerA);
            $this->fail('Store A actor must not deactivate Store B product.');
        } catch (DeletionException) {
            $this->assertTrue((bool) $productB->fresh()->is_active);
        }

        $productB->update(['is_active' => false]);

        try {
            $this->service->activate($productB, $this->storeManagerA);
            $this->fail('Store A actor must not activate Store B product.');
        } catch (DeletionException) {
            $this->assertFalse((bool) $productB->fresh()->is_active);
        }

        try {
            $this->service->assertCanDeactivateUser($storeBUser, $this->storeManagerA);
            $this->fail('Store A actor must not pass assertCanDeactivateUser for Store B user.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.unauthorized_management'), $e->getMessage());
        }

        // Same cross-store protection holds even when Store A manager IS authenticated
        $this->actingAs($this->storeManagerA);
        $this->assertTrue($this->service->check($productB, $this->storeManagerA)->hasBlocker('unauthorized'));
        try {
            $this->service->delete($productB, $this->storeManagerA);
            $this->fail('Authenticated Store A actor must receive unauthorized exception for Store B product.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.unauthorized_management'), $e->getMessage());
        }

        // 2. Company A admin cannot check, delete, deactivate, or activate Company B records (without session)
        auth()->logout();

        foreach ([$otherStore, $otherProduct, $otherCustomer] as $foreignTenantRecord) {
            $check = $this->service->check($foreignTenantRecord, $this->companyAdmin);
            $this->assertFalse($check->canDelete);
            $this->assertTrue($check->hasBlocker('unauthorized'));

            try {
                $this->service->delete($foreignTenantRecord, $this->companyAdmin);
                $this->fail('Company A admin must not delete Company B record '.$foreignTenantRecord::class);
            } catch (DeletionException $e) {
                $this->assertSame(__('deletion.unauthorized_management'), $e->getMessage());
                $this->assertDatabaseHas($foreignTenantRecord->getTable(), ['id' => $foreignTenantRecord->id]);
            }

            try {
                $this->service->deactivate($foreignTenantRecord, $this->companyAdmin);
                $this->fail('Company A admin must not deactivate Company B record '.$foreignTenantRecord::class);
            } catch (DeletionException) {
                $this->assertTrue((bool) $foreignTenantRecord->fresh()->is_active);
            }
        }

        try {
            $this->service->assertCanDeactivateStore($otherStore, $this->companyAdmin);
            $this->fail('Company A admin must not pass assertCanDeactivateStore for Company B store.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.unauthorized_management'), $e->getMessage());
        }

        try {
            $this->service->assertCanDeactivateUser($otherUser, $this->companyAdmin);
            $this->fail('Company A admin must not pass assertCanDeactivateUser for Company B user.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.unauthorized_management'), $e->getMessage());
        }

        // 3. Same-store actor can delete their own unused draft item & product cleanly without session
        $ownProduct = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
        ]);
        $this->assertTrue($this->service->check($ownProduct, $this->storeManagerA)->canDelete);
        $this->service->delete($ownProduct, $this->storeManagerA);
        $this->assertDatabaseMissing('products', ['id' => $ownProduct->id]);
    }

    public function test_financial_document_item_guards_fail_closed_when_parent_is_hidden_by_global_scopes(): void
    {
        $uomA = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $productA = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $variantA = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $productA->id,
            'uom_id' => $uomA->id,
        ]);
        $draftInvoiceA = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        $draftItemA = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $draftInvoiceA->id,
            'product_variant_id' => $variantA->id,
        ]);
        $finalInvoiceA = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'status' => SaleInvoiceStatus::Finalized,
        ]);
        $finalItemA = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $finalInvoiceA->id,
            'product_variant_id' => $variantA->id,
        ]);

        $uomB = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeB->id]);
        $productB = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeB->id]);
        $variantB = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'product_id' => $productB->id,
            'uom_id' => $uomB->id,
        ]);
        $draftInvoiceB = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        $draftItemB = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $draftInvoiceB->id,
            'product_variant_id' => $variantB->id,
        ]);
        $finalInvoiceB = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'status' => SaleInvoiceStatus::Finalized,
        ]);
        $finalItemB = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $finalInvoiceB->id,
            'product_variant_id' => $variantB->id,
        ]);

        $otherCompany = Company::factory()->create(['is_active' => true]);
        $otherStore = Store::factory()->create(['company_id' => $otherCompany->id, 'is_active' => true]);
        $otherUom = UnitOfMeasure::factory()->create(['company_id' => $otherCompany->id, 'store_id' => $otherStore->id]);
        $otherProduct = Product::factory()->create(['company_id' => $otherCompany->id, 'store_id' => $otherStore->id]);
        $otherVariant = ProductVariant::factory()->create([
            'company_id' => $otherCompany->id,
            'store_id' => $otherStore->id,
            'product_id' => $otherProduct->id,
            'uom_id' => $otherUom->id,
        ]);
        $otherDraftInvoice = SaleInvoice::factory()->create([
            'company_id' => $otherCompany->id,
            'store_id' => $otherStore->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        $otherDraftItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $otherDraftInvoice->id,
            'product_variant_id' => $otherVariant->id,
        ]);

        // 1. Authenticated Store A manager: foreign-store items fail closed on both service check (even without $actor) and direct Eloquent delete
        $this->actingAs($this->storeManagerA);

        foreach ([$draftItemB, $finalItemB, $otherDraftItem] as $foreignItem) {
            $checkWithoutActor = $this->service->check($foreignItem);
            $this->assertFalse($checkWithoutActor->canDelete);
            $this->assertTrue($checkWithoutActor->hasBlocker('unauthorized'));

            $checkWithActor = $this->service->check($foreignItem, $this->storeManagerA);
            $this->assertFalse($checkWithActor->canDelete);
            $this->assertTrue($checkWithActor->hasBlocker('unauthorized'));

            try {
                $foreignItem->delete();
                $this->fail('Direct Eloquent delete must fail closed when parent invoice is outside global scope.');
            } catch (DeletionException $e) {
                $this->assertSame(__('deletion.unauthorized_management'), $e->getMessage());
                $this->assertDatabaseHas('sale_invoice_items', ['id' => $foreignItem->id]);
            }
        }

        // Same-store finalized item still reports finalized_document
        $ownFinalCheck = $this->service->check($finalItemA, $this->storeManagerA);
        $this->assertFalse($ownFinalCheck->canDelete);
        $this->assertTrue($ownFinalCheck->hasBlocker('finalized_document'));

        try {
            $finalItemA->delete();
            $this->fail('Same-store finalized item must not be deletable.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.cannot_delete_finalized_document'), $e->getMessage());
            $this->assertDatabaseHas('sale_invoice_items', ['id' => $finalItemA->id]);
        }

        // Same-store draft item remains deletable
        $this->assertTrue($this->service->check($draftItemA, $this->storeManagerA)->canDelete);
        $this->service->delete($draftItemA, $this->storeManagerA);
        $this->assertDatabaseMissing('sale_invoice_items', ['id' => $draftItemA->id]);

        // 2. Authenticated Company A admin: can delete Store B draft item, blocked on Company B item
        $this->actingAs($this->companyAdmin);

        $otherCompanyCheck = $this->service->check($otherDraftItem);
        $this->assertFalse($otherCompanyCheck->canDelete);
        $this->assertTrue($otherCompanyCheck->hasBlocker('unauthorized'));

        try {
            $otherDraftItem->delete();
            $this->fail('Company A admin must not delete Company B invoice item directly.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.unauthorized_management'), $e->getMessage());
            $this->assertDatabaseHas('sale_invoice_items', ['id' => $otherDraftItem->id]);
        }

        $this->assertTrue($this->service->check($draftItemB, $this->companyAdmin)->canDelete);
        $this->service->delete($draftItemB, $this->companyAdmin);
        $this->assertDatabaseMissing('sale_invoice_items', ['id' => $draftItemB->id]);
    }
}
