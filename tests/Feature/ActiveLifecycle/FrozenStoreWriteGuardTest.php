<?php

namespace Tests\Feature\ActiveLifecycle;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\AdjustmentReason;
use App\Enums\CashMovementType;
use App\Enums\CashShiftStatus;
use App\Enums\ExtraItemActionType;
use App\Enums\MovementDirection;
use App\Enums\MovementType;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseReturnStatus;
use App\Enums\Roles;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SaleReturnStatus;
use App\Exceptions\DeletionException;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\InvoiceExtraItemPreset;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceExtraItem;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnExtraItem;
use App\Models\PurchaseReturnItem;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceExtraItem;
use App\Models\SaleInvoiceItem;
use App\Models\SaleReturnExtraItem;
use App\Models\SaleReturnInvoice;
use App\Models\SaleReturnInvoiceItem;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Vendor;
use App\Services\CashShiftService;
use App\Services\InventoryService;
use App\Services\SafeDeletionService;
use App\Support\ActiveStoreGuard;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class FrozenStoreWriteGuardTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $storeA;

    private Store $storeB;

    private User $companyAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        setPermissionsTeamId($this->company->id);

        $this->storeA = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_en' => 'Branch A',
            'name_ar' => 'فرع أ',
            'is_active' => true,
        ]);

        $this->storeB = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_en' => 'Branch B',
            'name_ar' => 'فرع ب',
            'is_active' => true,
        ]);

        $this->companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->companyAdmin->assignRole(Roles::COMPANY_ADMIN->value);
    }

    public function test_all_16_belongs_to_store_models_and_all_9_child_models_block_writes_when_store_is_inactive(): void
    {
        // Seed all 16 BelongsToStore models + all 9 child models while storeA is active
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $attribute = Attribute::create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'name_en' => 'Size', 'name_ar' => 'مقاس']);
        $attributeValue = AttributeValue::create(['attribute_id' => $attribute->id, 'value_en' => 'XL', 'value_ar' => 'كبير']);
        $category = ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'category_id' => $category->id]);
        $variant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
        ]);
        $barcode = ProductBarcode::create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_variant_id' => $variant->id,
            'barcode' => '6229990001112',
        ]);
        $destination = ShippingDestination::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'name' => 'Zone A']);
        $preset = InvoiceExtraItemPreset::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $storeUser = User::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'is_active' => true]);
        $customer = Customer::factory()->create(['company_id' => $this->company->id]);
        $vendor = Vendor::create(['company_id' => $this->company->id, 'name' => 'Test Supplier', 'is_active' => true]);

        $cashShift = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'user_id' => $storeUser->id,
            'status' => CashShiftStatus::Closed,
            'closed_at' => now(),
        ]);
        $cashMovement = CashMovement::create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'cash_shift_id' => $cashShift->id,
            'user_id' => $storeUser->id,
            'type' => CashMovementType::CashIn,
            'amount' => 50,
            'reason' => 'Init',
        ]);
        $invMovement = InventoryService::make()->adjustStock($variant, 5, MovementDirection::In, AdjustmentReason::Damaged, 'Init');

        $saleInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'customer_id' => $customer->id,
            'status' => SaleInvoiceStatus::Draft,
            'created_by' => $this->companyAdmin->id,
        ]);
        $saleItem = SaleInvoiceItem::create([
            'sale_invoice_id' => $saleInvoice->id,
            'product_variant_id' => $variant->id,
            'price_type' => PriceType::Retail,
            'quantity' => 1,
            'unit_price' => 10,
            'subtotal' => 10,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 10,
        ]);
        $saleExtra = SaleInvoiceExtraItem::create([
            'sale_invoice_id' => $saleInvoice->id,
            'name' => 'Packaging',
            'action_type' => ExtraItemActionType::Addition,
            'amount' => 5,
        ]);

        $saleReturn = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'original_invoice_id' => $saleInvoice->id,
            'customer_id' => $customer->id,
            'status' => SaleReturnStatus::Draft,
            'created_by' => $this->companyAdmin->id,
        ]);
        $saleReturnItem = SaleReturnInvoiceItem::create([
            'sale_return_invoice_id' => $saleReturn->id,
            'original_item_id' => $saleItem->id,
            'product_variant_id' => $variant->id,
            'quantity' => 1,
            'unit_price' => 10,
            'effective_unit_refund' => 10,
            'item_refund_total' => 10,
        ]);
        $saleReturnExtra = SaleReturnExtraItem::create([
            'sale_return_invoice_id' => $saleReturn->id,
            'name' => 'Restock Fee',
            'action_type' => ExtraItemActionType::Subtraction,
            'amount' => 2,
        ]);

        $purchaseInvoice = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'vendor_id' => $vendor->id,
            'invoice_number' => 'PI-FRZ-001',
            'status' => PurchaseInvoiceStatus::Draft,
            'received_at' => now(),
            'created_by' => $this->companyAdmin->id,
        ]);
        $purchaseItem = PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $purchaseInvoice->id,
            'product_variant_id' => $variant->id,
            'quantity' => 2,
            'unit_cost' => 8,
            'subtotal' => 16,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 16,
        ]);
        $purchaseExtra = PurchaseInvoiceExtraItem::create([
            'purchase_invoice_id' => $purchaseInvoice->id,
            'name' => 'Freight',
            'action_type' => ExtraItemActionType::Addition,
            'amount' => 10,
        ]);

        $purchaseReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'vendor_id' => $vendor->id,
            'original_invoice_id' => $purchaseInvoice->id,
            'return_number' => 'PR-FRZ-001',
            'status' => PurchaseReturnStatus::Draft,
            'returned_at' => now(),
            'return_reason' => 'Damaged',
            'created_by' => $this->companyAdmin->id,
        ]);
        $purchaseReturnItem = PurchaseReturnItem::create([
            'purchase_return_id' => $purchaseReturn->id,
            'original_item_id' => $purchaseItem->id,
            'product_variant_id' => $variant->id,
            'quantity' => 1,
            'unit_cost' => 8,
            'effective_unit_refund' => 8,
            'subtotal' => 8,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 8,
        ]);
        $purchaseReturnExtra = PurchaseReturnExtraItem::create([
            'purchase_return_id' => $purchaseReturn->id,
            'name' => 'Credit Adjustment',
            'action_type' => ExtraItemActionType::Subtraction,
            'amount' => 1,
        ]);

        // Freeze Store A
        $this->storeA->update(['is_active' => false]);

        // All 16 BelongsToStore models: creates blocked
        $createOperations = [
            'Product' => fn () => Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]),
            'ProductVariant' => fn () => ProductVariant::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'product_id' => $product->id, 'uom_id' => $uom->id]),
            'ProductCategory' => fn () => ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]),
            'ShippingDestination' => fn () => ShippingDestination::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'name' => 'Blocked Zone']),
            'InvoiceExtraItemPreset' => fn () => InvoiceExtraItemPreset::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]),
            'User' => fn () => User::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]),
            'Attribute' => fn () => Attribute::create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'name_en' => 'Color', 'name_ar' => 'لون']),
            'UnitOfMeasure' => fn () => UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]),
            'ProductBarcode' => fn () => ProductBarcode::create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'product_variant_id' => $variant->id, 'barcode' => '6229990009999']),
            'SaleInvoice' => fn () => SaleInvoice::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]),
            'SaleReturnInvoice' => fn () => SaleReturnInvoice::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'original_invoice_id' => $saleInvoice->id]),
            'PurchaseInvoice' => fn () => PurchaseInvoice::create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'vendor_id' => $vendor->id, 'invoice_number' => 'PI-FRZ-NEW', 'status' => PurchaseInvoiceStatus::Draft, 'received_at' => now(), 'created_by' => $this->companyAdmin->id]),
            'PurchaseReturn' => fn () => PurchaseReturn::create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'vendor_id' => $vendor->id, 'original_invoice_id' => $purchaseInvoice->id, 'return_number' => 'PR-FRZ-NEW', 'status' => PurchaseReturnStatus::Draft, 'returned_at' => now(), 'return_reason' => 'Test', 'created_by' => $this->companyAdmin->id]),
            'CashShift' => fn () => CashShift::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'user_id' => $storeUser->id]),
            'CashMovement' => fn () => CashMovement::create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'cash_shift_id' => $cashShift->id, 'user_id' => $storeUser->id, 'type' => CashMovementType::CashIn, 'amount' => 10, 'reason' => 'Blocked']),
            'InventoryMovement' => fn () => InventoryMovement::create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'variant_id' => $variant->id, 'type' => MovementType::AdjustmentAdd, 'quantity' => 1, 'direction' => MovementDirection::In, 'created_at' => now()]),
        ];

        foreach ($createOperations as $label => $operation) {
            $this->assertThrowsInactiveStoreException($operation, "Create {$label}");
        }

        // All 15 non-User BelongsToStore models: updates blocked
        $updateOperations = [
            'Product' => fn () => $product->update(['name_en' => 'Changed']),
            'ProductVariant' => fn () => $variant->update(['retail_price' => 99]),
            'ProductCategory' => fn () => $category->update(['name_en' => 'Changed']),
            'ShippingDestination' => fn () => $destination->update(['cost' => 99]),
            'InvoiceExtraItemPreset' => fn () => $preset->update(['amount' => 99]),
            'Attribute' => fn () => $attribute->update(['name_en' => 'Changed']),
            'UnitOfMeasure' => fn () => $uom->update(['name_en' => 'Changed']),
            'ProductBarcode' => fn () => $barcode->update(['barcode' => '6229990008888']),
            'SaleInvoice' => fn () => $saleInvoice->update(['notes' => 'Changed']),
            'SaleReturnInvoice' => fn () => $saleReturn->update(['notes' => 'Changed']),
            'PurchaseInvoice' => fn () => $purchaseInvoice->update(['notes' => 'Changed']),
            'PurchaseReturn' => fn () => $purchaseReturn->update(['notes' => 'Changed']),
            'CashShift' => fn () => $cashShift->update(['notes' => 'Changed']),
            'CashMovement' => fn () => $cashMovement->update(['reason' => 'Changed']),
            'InventoryMovement' => fn () => $invMovement->update(['notes' => 'Changed']),
        ];

        foreach ($updateOperations as $label => $operation) {
            $this->assertThrowsInactiveStoreException($operation, "Update {$label}");
        }

        // All 9 store-owned child models: creates & updates blocked
        $childOperations = [
            'Create AttributeValue' => fn () => AttributeValue::create(['attribute_id' => $attribute->id, 'value_en' => 'XXL', 'value_ar' => 'كبير جدا']),
            'Update AttributeValue' => fn () => $attributeValue->update(['value_en' => 'Changed']),
            'Create SaleInvoiceItem' => fn () => SaleInvoiceItem::create(['sale_invoice_id' => $saleInvoice->id, 'product_variant_id' => $variant->id, 'price_type' => PriceType::Retail, 'quantity' => 1, 'unit_price' => 10, 'subtotal' => 10, 'tax_rate' => 0, 'tax_amount' => 0, 'line_total' => 10]),
            'Update SaleInvoiceItem' => fn () => $saleItem->update(['quantity' => 2]),
            'Create SaleInvoiceExtraItem' => fn () => SaleInvoiceExtraItem::create(['sale_invoice_id' => $saleInvoice->id, 'name' => 'Fee', 'action_type' => ExtraItemActionType::Addition, 'amount' => 1]),
            'Update SaleInvoiceExtraItem' => fn () => $saleExtra->update(['amount' => 9]),
            'Create SaleReturnInvoiceItem' => fn () => SaleReturnInvoiceItem::create(['sale_return_invoice_id' => $saleReturn->id, 'original_item_id' => $saleItem->id, 'product_variant_id' => $variant->id, 'quantity' => 1, 'unit_price' => 10, 'effective_unit_refund' => 10, 'item_refund_total' => 10]),
            'Update SaleReturnInvoiceItem' => fn () => $saleReturnItem->update(['notes' => 'Changed']),
            'Create SaleReturnExtraItem' => fn () => SaleReturnExtraItem::create(['sale_return_invoice_id' => $saleReturn->id, 'name' => 'Fee', 'action_type' => ExtraItemActionType::Addition, 'amount' => 1]),
            'Update SaleReturnExtraItem' => fn () => $saleReturnExtra->update(['amount' => 9]),
            'Create PurchaseInvoiceItem' => fn () => PurchaseInvoiceItem::create(['purchase_invoice_id' => $purchaseInvoice->id, 'product_variant_id' => $variant->id, 'quantity' => 1, 'unit_cost' => 8, 'subtotal' => 8, 'tax_rate' => 0, 'tax_amount' => 0, 'line_total' => 8]),
            'Update PurchaseInvoiceItem' => fn () => $purchaseItem->update(['quantity' => 3]),
            'Create PurchaseInvoiceExtraItem' => fn () => PurchaseInvoiceExtraItem::create(['purchase_invoice_id' => $purchaseInvoice->id, 'name' => 'Fee', 'action_type' => ExtraItemActionType::Addition, 'amount' => 1]),
            'Update PurchaseInvoiceExtraItem' => fn () => $purchaseExtra->update(['amount' => 9]),
            'Create PurchaseReturnItem' => fn () => PurchaseReturnItem::create(['purchase_return_id' => $purchaseReturn->id, 'original_item_id' => $purchaseItem->id, 'product_variant_id' => $variant->id, 'quantity' => 1, 'unit_cost' => 8, 'effective_unit_refund' => 8, 'subtotal' => 8, 'tax_rate' => 0, 'tax_amount' => 0, 'line_total' => 8]),
            'Update PurchaseReturnItem' => fn () => $purchaseReturnItem->update(['notes' => 'Changed']),
            'Create PurchaseReturnExtraItem' => fn () => PurchaseReturnExtraItem::create(['purchase_return_id' => $purchaseReturn->id, 'name' => 'Fee', 'action_type' => ExtraItemActionType::Addition, 'amount' => 1]),
            'Update PurchaseReturnExtraItem' => fn () => $purchaseReturnExtra->update(['amount' => 9]),
        ];

        foreach ($childOperations as $label => $operation) {
            $this->assertThrowsInactiveStoreException($operation, $label);
        }
    }

    public function test_store_id_reassignment_bypass_and_immutability_are_blocked(): void
    {
        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);

        // Even between two active stores, non-User store_id is immutable
        try {
            $product->update(['store_id' => $this->storeB->id]);
            $this->fail('Expected DeletionException when moving Product between active stores.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.unauthorized_management'), $e->getMessage());
        }

        // Moving record out of an inactive store into an active store is blocked with inactiveStoreOperationNotAllowed
        $this->storeA->update(['is_active' => false]);
        $this->assertThrowsInactiveStoreException(
            fn () => $product->fresh()->update(['store_id' => $this->storeB->id]),
            'Move product from Inactive Store A to Active Store B'
        );
    }

    public function test_all_four_whitelisted_escapes_work_cleanly_including_remember_me_logout_and_token_revocation(): void
    {
        // Escape 1: Creating a brand-new Store with is_active = false auto-seeds UOMs & Attributes cleanly
        $newInactiveStore = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_en' => 'Pre-Launch Branch',
            'name_ar' => 'فرع تحت الإنشاء',
            'is_active' => false,
        ]);
        $this->assertFalse((bool) $newInactiveStore->is_active);
        $this->assertGreaterThan(0, UnitOfMeasure::query()->filterByStore($newInactiveStore->id)->count());
        $this->assertGreaterThan(0, Attribute::query()->filterByStore($newInactiveStore->id)->count());

        // Escape 2: Editing and reactivating the Store itself succeeds
        $newInactiveStore->update(['name_en' => 'Pre-Launch Branch Updated']);
        $this->assertSame('Pre-Launch Branch Updated', $newInactiveStore->fresh()->name_en);

        // Prepare existing store user with remember_token & draft invoice before closing storeA
        $staff = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
            'remember_token' => Str::random(60),
        ]);
        $draftInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'status' => SaleInvoiceStatus::Draft,
            'payment_method' => PaymentMethod::Cash,
            'created_by' => $this->companyAdmin->id,
        ]);

        // Deactivate Store A via SafeDeletionService -> clears remember_token immediately
        SafeDeletionService::make()->deactivate($this->storeA, $this->companyAdmin);
        $this->assertFalse((bool) $this->storeA->fresh()->is_active);
        $this->assertNull($staff->fresh()->remember_token);

        // Escape 3a: Simulating SessionGuard::cycleRememberToken() (remember_token-only save) on closed store NEVER crashes
        $staff->setRememberToken(Str::random(60));
        $staff->save();
        $this->assertNotNull($staff->fresh()->remember_token);

        // Escape 3b: Administrative edit & deactivation/reactivation of existing User on closed store succeeds
        $staff->update(['name' => 'Ex-Employee Updated']);
        $this->assertSame('Ex-Employee Updated', $staff->fresh()->name);

        SafeDeletionService::make()->deactivate($staff, $this->companyAdmin);
        $this->assertFalse((bool) $staff->fresh()->is_active);
        $this->assertNull($staff->fresh()->remember_token);

        SafeDeletionService::make()->activate($staff, $this->companyAdmin);
        $this->assertTrue((bool) $staff->fresh()->is_active);

        // Blocked User cases on closed store: creating NEW user and assigning null -> inactive store
        $this->assertThrowsInactiveStoreException(
            fn () => User::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]),
            'Create new user on inactive store'
        );

        $companyLevelStaff = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->assertThrowsInactiveStoreException(
            fn () => $companyLevelStaff->update(['store_id' => $this->storeA->id]),
            'Assign null -> inactive store on User'
        );

        // Escape 4: Hard-deleting draft/unused records and empty inactive stores via SafeDeletionService::delete() succeeds
        SafeDeletionService::make()->delete($draftInvoice, $this->companyAdmin);
        $this->assertDatabaseMissing('sale_invoices', ['id' => $draftInvoice->id]);

        SafeDeletionService::make()->delete($newInactiveStore, $this->companyAdmin);
        $this->assertDatabaseMissing('stores', ['id' => $newInactiveStore->id]);
    }

    public function test_mid_request_context_cache_invalidates_immediately_on_store_flip(): void
    {
        // Active write caches store_active:id = true in Context
        $cat1 = ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $this->assertNotNull($cat1->id);

        // Flip store inactive in same request -> Context cache invalidated by Store::saved()
        $this->storeA->update(['is_active' => false]);
        $this->assertThrowsInactiveStoreException(
            fn () => ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]),
            'Immediate block after deactivate'
        );

        // Flip store active again in same request -> immediately allowed
        $this->storeA->update(['is_active' => true]);
        $cat2 = ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $this->assertNotNull($cat2->id);
    }

    public function test_services_enforce_active_store_with_proper_exceptions(): void
    {
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'is_active' => true]);
        $variant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'is_active' => true,
        ]);

        $this->storeA->update(['is_active' => false]);

        // InventoryService::adjustStock (including 0-stock outbound check) & setOpeningStock
        $this->assertThrowsInactiveStoreException(
            fn () => InventoryService::make()->adjustStock($variant, 2, MovementDirection::In, AdjustmentReason::Damaged, 'Blocked'),
            'InventoryService::adjustStock on inactive store'
        );
        $this->assertThrowsInactiveStoreException(
            fn () => InventoryService::make()->adjustStock($variant, 999, MovementDirection::Out, AdjustmentReason::Damaged, 'Blocked outbound over stock'),
            'InventoryService::adjustStock outbound over stock on inactive store'
        );
        $this->assertThrowsInactiveStoreException(
            fn () => InventoryService::make()->setOpeningStock($variant, 5, 'Blocked'),
            'InventoryService::setOpeningStock on inactive store'
        );

        // SafeDeletionService::deactivate & activate on non-User store-owned record
        $this->assertThrowsInactiveStoreException(
            fn () => SafeDeletionService::make()->deactivate($product, $this->companyAdmin),
            'SafeDeletionService::deactivate Product on inactive store'
        );
        $this->assertThrowsInactiveStoreException(
            fn () => SafeDeletionService::make()->activate($product, $this->companyAdmin),
            'SafeDeletionService::activate Product on inactive store'
        );

        // CashShiftService::openShift throws DeletionException on inactive store, ModelNotFoundException on foreign/missing store
        $this->actingAs($this->companyAdmin);
        $this->assertThrowsInactiveStoreException(
            fn () => CashShiftService::make()->openShift($this->storeA->id, $this->companyAdmin->id, 100.00),
            'CashShiftService::openShift on inactive store'
        );

        $otherCompany = Company::factory()->create(['is_active' => true]);
        $foreignStore = Store::factory()->create(['company_id' => $otherCompany->id, 'is_active' => true]);

        $this->expectException(ModelNotFoundException::class);
        CashShiftService::make()->openShift($foreignStore->id, $this->companyAdmin->id, 100.00);
    }

    public function test_auto_filled_store_id_in_creating_event_cannot_bypass_frozen_store_guard(): void
    {
        $storeManager = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $storeManager->assignRole(Roles::STORE_MANAGER->value);

        $this->storeA->update(['is_active' => false]);
        $this->actingAs($storeManager);

        // Creating without explicit store_id relies on BelongsToStore::creating() auto-fill
        // (which runs AFTER `saving`); it must still be blocked by the frozen-store guard.
        $this->assertThrowsInactiveStoreException(
            fn () => ProductCategory::create([
                'company_id' => $this->company->id,
                'name_en' => 'Bypass Attempt Category',
                'name_ar' => 'محاولة تجاوز',
                'is_active' => true,
            ]),
            'Auto-filled store_id on ProductCategory::create'
        );

        $this->assertThrowsInactiveStoreException(
            fn () => User::create([
                'company_id' => $this->company->id,
                'name' => 'Bypass Attempt Staff',
                'email' => 'bypass-staff@example.com',
                'password' => 'password123',
                'is_active' => true,
            ]),
            'Auto-filled store_id on User::create'
        );
    }

    public function test_child_model_inaccessible_parent_fails_closed_and_store_deletion_invalidates_cache(): void
    {
        $attrA = Attribute::create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'name_en' => 'Attr A', 'name_ar' => 'صفة أ']);
        $attrValA = AttributeValue::create(['attribute_id' => $attrA->id, 'value_en' => 'Val A', 'value_ar' => 'قيمة أ']);

        $uomA = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $productA = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $variantA = ProductVariant::factory()->withStock(5)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $productA->id,
            'uom_id' => $uomA->id,
        ]);
        $saleA = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'status' => SaleInvoiceStatus::Draft,
            'created_by' => $this->companyAdmin->id,
        ]);
        $saleItemA = SaleInvoiceItem::create([
            'sale_invoice_id' => $saleA->id,
            'product_variant_id' => $variantA->id,
            'price_type' => PriceType::Retail,
            'quantity' => 1,
            'unit_price' => 10,
            'subtotal' => 10,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 10,
        ]);

        $storeBUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'is_active' => true,
        ]);
        $storeBUser->assignRole(Roles::STORE_MANAGER->value);

        // Parent lookups respect global scopes and fail closed when a child targets an out-of-scope parent
        $this->actingAs($storeBUser);

        $crossStoreOperations = [
            'Create AttributeValue for out-of-scope Attribute' => fn () => AttributeValue::create([
                'attribute_id' => $attrA->id,
                'value_en' => 'Unauthorized',
                'value_ar' => 'غير مصرح',
            ]),
            'Update AttributeValue for out-of-scope Attribute' => fn () => $attrValA->update(['value_en' => 'Tampered']),
            'Create SaleInvoiceItem for out-of-scope SaleInvoice' => fn () => SaleInvoiceItem::create([
                'sale_invoice_id' => $saleA->id,
                'product_variant_id' => $variantA->id,
                'price_type' => PriceType::Retail,
                'quantity' => 1,
                'unit_price' => 10,
                'subtotal' => 10,
                'tax_rate' => 0,
                'tax_amount' => 0,
                'line_total' => 10,
            ]),
            'Update SaleInvoiceItem for out-of-scope SaleInvoice' => fn () => $saleItemA->update(['quantity' => 2]),
        ];

        foreach ($crossStoreOperations as $label => $operation) {
            try {
                $operation();
                $this->fail("Expected DeletionException::unauthorizedManagement() for [{$label}].");
            } catch (DeletionException $e) {
                $this->assertSame(
                    __('deletion.unauthorized_management'),
                    $e->getMessage(),
                    "Unexpected exception message for [{$label}]."
                );
            }
        }

        // Deleting a store invalidates ActiveStoreGuard Context cache immediately
        $this->actingAs($this->companyAdmin);
        $ephemeralStore = Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);
        $this->assertTrue(ActiveStoreGuard::isStoreActive($ephemeralStore->id));

        SafeDeletionService::make()->delete($ephemeralStore, $this->companyAdmin);
        $this->assertFalse(ActiveStoreGuard::isStoreActive($ephemeralStore->id));
    }

    public function test_is_record_frozen_by_closed_store_handles_all_entity_types_and_avoids_n_plus_one(): void
    {
        $product1 = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $product2 = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $storeUser = User::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $customer = Customer::factory()->create(['company_id' => $this->company->id]);

        // Active store: both eager-loaded and unloaded return false
        $product1->load('store');
        $this->assertFalse(ActiveStoreGuard::isRecordFrozenByClosedStore($product1));
        $product1->unsetRelation('store');
        $this->assertFalse(ActiveStoreGuard::isRecordFrozenByClosedStore($product1));

        // Deactivate store A
        $this->storeA->update(['is_active' => false]);

        // Exempt records: null, Store itself, User, and shared entity without store_id
        $this->assertFalse(ActiveStoreGuard::isRecordFrozenByClosedStore(null));
        $this->assertFalse(ActiveStoreGuard::isRecordFrozenByClosedStore($this->storeA));
        $this->assertFalse(ActiveStoreGuard::isRecordFrozenByClosedStore($storeUser));
        $this->assertFalse(ActiveStoreGuard::isRecordFrozenByClosedStore($customer));

        // Eager-loaded store executes 0 SQL queries
        $product1->load('store');
        $product2->load('store');
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->assertTrue(ActiveStoreGuard::isRecordFrozenByClosedStore($product1));
            $this->assertTrue(ActiveStoreGuard::isRecordFrozenByClosedStore($product2));
            $this->assertCount(0, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }

        // Unloaded store falls back to per-request Context cache (1 SQL query for 2 records)
        $product1->unsetRelation('store');
        $product2->unsetRelation('store');
        ActiveStoreGuard::forget($this->storeA->id);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->assertTrue(ActiveStoreGuard::isRecordFrozenByClosedStore($product1));
            $this->assertTrue(ActiveStoreGuard::isRecordFrozenByClosedStore($product2));
            $this->assertCount(1, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }

        // Reactivating the store invalidates the Context cache immediately
        $this->storeA->update(['is_active' => true]);
        $this->assertFalse(ActiveStoreGuard::isRecordFrozenByClosedStore($product1));
    }

    private function assertThrowsInactiveStoreException(callable $callback, string $label): void
    {
        try {
            $callback();
            $this->fail("Expected DeletionException::inactiveStoreOperationNotAllowed() for [{$label}].");
        } catch (DeletionException $e) {
            $this->assertSame(
                __('deletion.inactive_store_operation_not_allowed'),
                $e->getMessage(),
                "Unexpected exception message for [{$label}]."
            );
        }
    }
}
