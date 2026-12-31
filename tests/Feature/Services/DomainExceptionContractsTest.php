<?php

namespace Tests\Feature\Services;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\CashMovementType;
use App\Enums\DiscountType;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseReturnStatus;
use App\Enums\Roles;
use App\Enums\SaleChannel;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SaleReturnStatus;
use App\Exceptions\CashShiftException;
use App\Exceptions\PurchaseInvoiceException;
use App\Exceptions\SaleInvoiceException;
use App\Exceptions\SaleReturnException;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\Company;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductCategory;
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
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Vendor;
use App\Services\CashShiftService;
use App\Services\PurchaseInvoiceService;
use App\Services\SaleInvoiceService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DomainExceptionContractsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $store;

    private Store $otherStore;

    private User $user;

    private ProductVariant $storeVariant;

    private ProductVariant $otherStoreVariant;

    private Vendor $vendor;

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
        $this->otherStore = Store::factory()->create([
            'company_id' => $this->company->id,
            'pos_require_open_shift' => false,
            'back_office_require_open_shift' => false,
        ]);

        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->company->id);

        $this->user = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->user->assignRole(Roles::COMPANY_ADMIN->value);

        $category = ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);
        $otherCategory = ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->otherStore->id]);
        $tax = TaxClass::factory()->create(['company_id' => $this->company->id, 'rate' => 0]);
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);
        $otherUom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->otherStore->id]);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'category_id' => $category->id,
            'tax_class_id' => $tax->id,
        ]);
        $otherProduct = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->otherStore->id,
            'category_id' => $otherCategory->id,
            'tax_class_id' => $tax->id,
        ]);

        $this->storeVariant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 100.00,
            'min_retail_price' => 80.00,
            'retail_is_price_negotiable' => false,
            'wholesale_enabled' => false,
        ]);

        $this->otherStoreVariant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->otherStore->id,
            'product_id' => $otherProduct->id,
            'uom_id' => $otherUom->id,
            'retail_price' => 100.00,
        ]);

        $this->vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Contract Vendor',
            'is_active' => true,
        ]);

        $this->actingAs($this->user);
    }

    public function test_sale_invoice_service_throws_localized_sale_invoice_exceptions_with_context_and_rollback(): void
    {
        $service = SaleInvoiceService::make();

        // 1. noItemsOrExtras
        $emptyInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        try {
            $service->finalize($emptyInvoice, SaleChannel::BackOffice, $this->user->id);
            $this->fail('Expected SaleInvoiceException::noItemsOrExtras');
        } catch (SaleInvoiceException $e) {
            $this->assertSame(__('sale_invoice.finalize_failed'), $e->getTitle());
            $this->assertSame(__('sale_invoice.no_items_or_extras'), $e->getMessage());
        }

        // 2. variantWrongStore provides localized message (no raw internal IDs leaked) + structured context()
        $crossStoreInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $crossStoreInvoice->id,
            'product_variant_id' => $this->otherStoreVariant->id,
            'price_type' => PriceType::Retail,
            'quantity' => 1,
            'unit_price' => 100,
            'line_total' => 100,
        ]);

        try {
            $service->finalize($crossStoreInvoice, SaleChannel::BackOffice, $this->user->id);
            $this->fail('Expected SaleInvoiceException::variantWrongStore');
        } catch (SaleInvoiceException $e) {
            $this->assertSame(__('sale_invoice.finalize_failed'), $e->getTitle());
            $this->assertSame(__('sale_invoice.product_wrong_store'), $e->getMessage());
            $this->assertSame([
                'variant_id' => $this->otherStoreVariant->id,
                'store_id' => $this->store->id,
            ], $e->context());
        }
        $this->assertSame(SaleInvoiceStatus::Draft, $crossStoreInvoice->fresh()->status);
        $this->assertSame(20.0, (float) $this->otherStoreVariant->fresh()->quantity);

        // 3. itemNotNegotiable on recalculateTotals
        $nonNegInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $nonNegInvoice->id,
            'product_variant_id' => $this->storeVariant->id,
            'price_type' => PriceType::Retail,
            'quantity' => 1,
            'unit_price' => 100,
            'unit_discount_amount' => 5,
            'discount_type' => DiscountType::Fixed,
            'line_total' => 95,
        ]);

        $this->expectException(SaleInvoiceException::class);
        $this->expectExceptionMessage(__('sale_invoice.item_not_negotiable', [
            'item' => $this->storeVariant->full_qualified_name,
        ]));
        $service->recalculateTotals($nonNegInvoice);
    }

    public function test_sale_return_finalize_throws_all_sale_return_exceptions_cleanly(): void
    {
        $service = SaleInvoiceService::make();

        $draftOrig = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        $finalOrig = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $origItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $finalOrig->id,
            'product_variant_id' => $this->storeVariant->id,
            'quantity' => 2,
            'unit_price' => 100,
            'line_total' => 200,
        ]);

        // 1. noItemsOrExtras
        $emptyReturn = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $finalOrig->id,
            'status' => SaleReturnStatus::Draft,
            'refund_method' => PaymentMethod::Card,
        ]);

        try {
            $service->finalizeReturn($emptyReturn, $this->user->id);
            $this->fail('Expected SaleReturnException::noItemsOrExtras');
        } catch (SaleReturnException $e) {
            $this->assertSame(__('sale_return.no_items_or_extras'), $e->getMessage());
        }

        // 2. refundMethodRequired
        $noRefundReturn = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $finalOrig->id,
            'status' => SaleReturnStatus::Draft,
            'refund_method' => null,
        ]);
        SaleReturnInvoiceItem::factory()->create([
            'sale_return_invoice_id' => $noRefundReturn->id,
            'original_item_id' => $origItem->id,
            'product_variant_id' => $this->storeVariant->id,
            'quantity' => 1,
            'unit_price' => 100,
            'effective_unit_refund' => 100,
            'item_refund_total' => 100,
        ]);

        try {
            $service->finalizeReturn($noRefundReturn, $this->user->id);
            $this->fail('Expected SaleReturnException::refundMethodRequired');
        } catch (SaleReturnException $e) {
            $this->assertSame(__('sale_return.refund_method_required'), $e->getMessage());
        }

        // 3. originalInvoiceNotFinalized
        $draftOrigReturn = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $draftOrig->id,
            'status' => SaleReturnStatus::Draft,
            'refund_method' => PaymentMethod::Card,
        ]);
        SaleReturnInvoiceItem::factory()->create([
            'sale_return_invoice_id' => $draftOrigReturn->id,
            'original_item_id' => $origItem->id,
            'product_variant_id' => $this->storeVariant->id,
            'quantity' => 1,
            'unit_price' => 100,
            'effective_unit_refund' => 100,
            'item_refund_total' => 100,
        ]);

        try {
            $service->finalizeReturn($draftOrigReturn, $this->user->id);
            $this->fail('Expected SaleReturnException::originalInvoiceNotFinalized');
        } catch (SaleReturnException $e) {
            $this->assertSame(__('sale_return.original_invoice_not_finalized'), $e->getMessage());
        }

        // 4. variantWrongStore with context()
        $wrongStoreReturn = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $finalOrig->id,
            'status' => SaleReturnStatus::Draft,
            'refund_method' => PaymentMethod::Card,
        ]);
        SaleReturnInvoiceItem::factory()->create([
            'sale_return_invoice_id' => $wrongStoreReturn->id,
            'original_item_id' => $origItem->id,
            'product_variant_id' => $this->otherStoreVariant->id,
            'quantity' => 1,
            'unit_price' => 100,
            'effective_unit_refund' => 100,
            'item_refund_total' => 100,
        ]);

        try {
            $service->finalizeReturn($wrongStoreReturn, $this->user->id);
            $this->fail('Expected SaleReturnException::variantWrongStore');
        } catch (SaleReturnException $e) {
            $this->assertSame(__('sale_return.product_wrong_store'), $e->getMessage());
            $this->assertSame([
                'variant_id' => $this->otherStoreVariant->id,
                'store_id' => $this->store->id,
            ], $e->context());
        }

        // 5. missingOriginalItem & exceedsReturnableQuantity
        $deletedOrigItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $finalOrig->id,
            'product_variant_id' => $this->storeVariant->id,
            'quantity' => 1,
            'unit_price' => 100,
            'line_total' => 100,
        ]);
        $missingOrigReturn = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $finalOrig->id,
            'status' => SaleReturnStatus::Draft,
            'refund_method' => PaymentMethod::Card,
        ]);
        SaleReturnInvoiceItem::factory()->create([
            'sale_return_invoice_id' => $missingOrigReturn->id,
            'original_item_id' => $deletedOrigItem->id,
            'product_variant_id' => $this->storeVariant->id,
            'quantity' => 1,
            'unit_price' => 100,
            'effective_unit_refund' => 100,
            'item_refund_total' => 100,
        ]);

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            DB::table('sale_invoice_items')->where('id', $deletedOrigItem->id)->delete();
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        try {
            $service->finalizeReturn($missingOrigReturn, $this->user->id);
            $this->fail('Expected SaleReturnException::missingOriginalItem');
        } catch (SaleReturnException $e) {
            $this->assertStringContainsString($this->storeVariant->full_qualified_name, $e->getMessage());
        }

        $exceedsReturn = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $finalOrig->id,
            'status' => SaleReturnStatus::Draft,
            'refund_method' => PaymentMethod::Card,
        ]);
        SaleReturnInvoiceItem::factory()->create([
            'sale_return_invoice_id' => $exceedsReturn->id,
            'original_item_id' => $origItem->id,
            'product_variant_id' => $this->storeVariant->id,
            'quantity' => 5,
            'unit_price' => 100,
            'effective_unit_refund' => 100,
            'item_refund_total' => 500,
        ]);

        try {
            $service->finalizeReturn($exceedsReturn, $this->user->id);
            $this->fail('Expected SaleReturnException::exceedsReturnableQuantity');
        } catch (SaleReturnException $e) {
            $this->assertSame(
                __('sale_return.exceeds_returnable_quantity_for_item', [
                    'max' => 2,
                    'item_name' => $this->storeVariant->full_qualified_name,
                ]),
                $e->getMessage()
            );
        }

        $this->assertSame(0, InventoryMovement::query()->count());
        $this->assertSame(20.0, (float) $this->storeVariant->fresh()->quantity);
    }

    public function test_purchase_invoice_service_throws_all_purchase_exceptions_with_context_and_rollback(): void
    {
        $service = PurchaseInvoiceService::make();

        // 1. invoiceNoItemsOrExtras
        $emptyPurchase = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'invoice_number' => 'PI-EMPTY-1',
            'status' => PurchaseInvoiceStatus::Draft,
            'received_at' => now(),
        ]);

        try {
            $service->finalize($emptyPurchase);
            $this->fail('Expected PurchaseInvoiceException::invoiceNoItemsOrExtras');
        } catch (PurchaseInvoiceException $e) {
            $this->assertSame(__('purchase_invoice.finalize_failed'), $e->getTitle());
            $this->assertSame(__('purchase_invoice.no_items_or_extras'), $e->getMessage());
        }

        // 2. invoiceVariantWrongStore + context()
        $wrongStorePurchase = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'invoice_number' => 'PI-WRONG-1',
            'status' => PurchaseInvoiceStatus::Draft,
            'received_at' => now(),
        ]);
        PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $wrongStorePurchase->id,
            'product_variant_id' => $this->otherStoreVariant->id,
            'quantity' => 2,
            'unit_cost' => 30,
            'subtotal' => 60,
            'line_total' => 60,
        ]);

        try {
            $service->finalize($wrongStorePurchase);
            $this->fail('Expected PurchaseInvoiceException::invoiceVariantWrongStore');
        } catch (PurchaseInvoiceException $e) {
            $this->assertSame(__('purchase_invoice.product_wrong_store'), $e->getMessage());
            $this->assertSame([
                'variant_id' => $this->otherStoreVariant->id,
                'store_id' => $this->store->id,
            ], $e->context());
        }
        $this->assertSame(PurchaseInvoiceStatus::Draft, $wrongStorePurchase->fresh()->status);

        // 3. returnNoItemsOrExtras, returnVariantWrongStore, exceedsReturnableQuantity
        $emptyReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'return_number' => 'PR-EMPTY-1',
            'status' => PurchaseReturnStatus::Draft,
            'returned_at' => now(),
            'return_reason' => 'Damaged',
        ]);

        try {
            $service->finalizeReturn($emptyReturn);
            $this->fail('Expected PurchaseInvoiceException::returnNoItemsOrExtras');
        } catch (PurchaseInvoiceException $e) {
            $this->assertSame(__('purchase_return.no_items_or_extras'), $e->getMessage());
        }

        $wrongStoreReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'return_number' => 'PR-WRONG-1',
            'status' => PurchaseReturnStatus::Draft,
            'returned_at' => now(),
            'return_reason' => 'Damaged',
        ]);
        PurchaseReturnItem::create([
            'purchase_return_id' => $wrongStoreReturn->id,
            'product_variant_id' => $this->otherStoreVariant->id,
            'quantity' => 1,
            'unit_cost' => 30,
            'effective_unit_refund' => 30,
            'subtotal' => 30,
        ]);

        try {
            $service->finalizeReturn($wrongStoreReturn);
            $this->fail('Expected PurchaseInvoiceException::returnVariantWrongStore');
        } catch (PurchaseInvoiceException $e) {
            $this->assertSame(__('purchase_return.product_wrong_store'), $e->getMessage());
            $this->assertSame([
                'variant_id' => $this->otherStoreVariant->id,
                'store_id' => $this->store->id,
            ], $e->context());
        }

        $finalPurchase = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'invoice_number' => 'PI-FINAL-99',
            'status' => PurchaseInvoiceStatus::Finalized,
            'received_at' => now(),
            'subtotal' => 90,
            'total_amount' => 90,
        ]);
        $finalItem = PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $finalPurchase->id,
            'product_variant_id' => $this->storeVariant->id,
            'quantity' => 3,
            'unit_cost' => 30,
            'subtotal' => 90,
            'line_total' => 90,
        ]);
        $exceedsReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'original_invoice_id' => $finalPurchase->id,
            'return_number' => 'PR-EXCESS-1',
            'status' => PurchaseReturnStatus::Draft,
            'returned_at' => now(),
            'return_reason' => 'Damaged',
        ]);
        PurchaseReturnItem::create([
            'purchase_return_id' => $exceedsReturn->id,
            'original_item_id' => $finalItem->id,
            'product_variant_id' => $this->storeVariant->id,
            'quantity' => 7,
            'unit_cost' => 30,
            'effective_unit_refund' => 30,
            'subtotal' => 210,
        ]);

        try {
            $service->finalizeReturn($exceedsReturn);
            $this->fail('Expected PurchaseInvoiceException::exceedsReturnableQuantity');
        } catch (PurchaseInvoiceException $e) {
            $this->assertSame(__('purchase_return.exceeds_returnable_quantity', ['max' => 3]), $e->getMessage());
        }

        $this->assertSame(0, InventoryMovement::query()->count());
        $this->assertSame(20.0, (float) $this->storeVariant->fresh()->quantity);
    }

    public function test_cash_shift_service_exception_contracts_enforce_validation_conflicts_and_rollback(): void
    {
        $service = CashShiftService::make();

        // 1. Store enforcement for POS vs Back-Office
        $this->store->update(['pos_require_open_shift' => true, 'back_office_require_open_shift' => true]);

        try {
            $service->resolveActiveShiftForCheckout($this->store->id, $this->user->id, SaleChannel::Pos);
            $this->fail('Expected CashShiftException::openShiftRequired');
        } catch (CashShiftException $e) {
            $this->assertSame(__('cash_shift.open_shift_required'), $e->getMessage());
            $this->assertFalse($e->isConflict());
        }

        try {
            $service->resolveActiveShiftForCheckout($this->store->id, $this->user->id, SaleChannel::BackOffice);
            $this->fail('Expected CashShiftException::backOfficeOpenShiftRequired');
        } catch (CashShiftException $e) {
            $this->assertSame(__('cash_shift.back_office_open_shift_required'), $e->getMessage());
            $this->assertFalse($e->isConflict());
        }

        // 2. Invalid amounts & blank reason (HTTP numeric validation + strict float types make is_finite() unnecessary per Decision AR-8)
        foreach ([-1.0, -0.01] as $badFloat) {
            try {
                $service->openShift($this->store->id, $this->user->id, $badFloat);
                $this->fail('Expected CashShiftException::invalidAmount');
            } catch (CashShiftException $e) {
                $this->assertSame(__('cash_shift.invalid_amount'), $e->getMessage());
            }
        }
        $this->assertSame(0, CashShift::query()->count());

        $shift = $service->openShift($this->store->id, $this->user->id, 100.00);

        foreach ([0.0, -5.0] as $badMovement) {
            try {
                $service->recordMovement($shift, $this->user->id, CashMovementType::CashIn, $badMovement, 'Test');
                $this->fail('Expected CashShiftException::invalidAmount');
            } catch (CashShiftException $e) {
                $this->assertSame(__('cash_shift.invalid_amount'), $e->getMessage());
            }
        }

        try {
            $service->recordMovement($shift, $this->user->id, CashMovementType::CashIn, 15.00, '   ');
            $this->fail('Expected CashShiftException::invalidReason');
        } catch (CashShiftException $e) {
            $this->assertFalse($e->isConflict());
            $this->assertSame(__('cash_shift.record_movement_failed'), $e->getTitle());
            $this->assertSame(__('cash_shift.invalid_reason'), $e->getMessage());
        }
        $this->assertSame(0, CashMovement::query()->count());

        // 3. Conflicts mark isConflict() === true
        $service->closeShift($shift, $this->user->id, 100.00);

        try {
            $service->recordMovement($shift, $this->user->id, CashMovementType::CashIn, 10.0, 'Late movement');
            $this->fail('Expected CashShiftException::cannotModifyClosedShift');
        } catch (CashShiftException $e) {
            $this->assertTrue($e->isConflict());
            $this->assertSame(__('cash_shift.cannot_modify_closed_shift'), $e->getMessage());
        }

        try {
            $service->closeShift($shift, $this->user->id, 100.00);
            $this->fail('Expected CashShiftException::shiftAlreadyClosed');
        } catch (CashShiftException $e) {
            $this->assertTrue($e->isConflict());
            $this->assertSame(__('cash_shift.shift_already_closed'), $e->getMessage());
        }
    }
}
