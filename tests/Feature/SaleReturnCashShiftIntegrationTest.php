<?php

namespace Tests\Feature;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\DTOs\Checkout\CartItemDTO;
use App\DTOs\Checkout\CheckoutMetaDataDTO;
use App\Enums\CashMovementType;
use App\Enums\CashShiftStatus;
use App\Enums\CashSource;
use App\Enums\ExtraItemActionType;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\Roles;
use App\Enums\SaleInvoiceReturnStatus;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SaleReturnStatus;
use App\Exceptions\CashShiftException;
use App\Exceptions\SaleReturnException;
use App\Models\CashMovement;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceItem;
use App\Models\SaleReturnExtraItem;
use App\Models\SaleReturnInvoice;
use App\Models\SaleReturnInvoiceItem;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Services\CashShiftService;
use App\Services\PosCheckoutService;
use App\Services\SaleInvoiceService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class SaleReturnCashShiftIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Store $storeA;

    protected Store $storeB;

    protected User $cashierA;

    protected User $managerA;

    protected User $admin;

    protected Customer $customer;

    protected ProductVariant $variantA;

    protected ProductVariant $variantB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true, 'currency_symbol' => 'EGP']);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        setPermissionsTeamId($this->company->id);

        $this->storeA = Store::factory()->create([
            'company_id' => $this->company->id,
            'pos_require_open_shift' => false,
            'back_office_require_open_shift' => false,
        ]);

        $this->storeB = Store::factory()->create([
            'company_id' => $this->company->id,
            'pos_require_open_shift' => false,
            'back_office_require_open_shift' => false,
        ]);

        $this->cashierA = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $this->cashierA->assignRole(Roles::CASHIER->value);

        $this->managerA = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $this->managerA->assignRole(Roles::STORE_MANAGER->value);

        $this->admin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->admin->assignRole(Roles::COMPANY_ADMIN->value);

        $this->customer = Customer::factory()->create(['company_id' => $this->company->id]);

        $taxClass = TaxClass::factory()->create(['company_id' => $this->company->id, 'rate' => 0]);

        $this->variantA = $this->createVariantForStore($this->storeA, $taxClass, 100.00, 100.0);
        $this->variantB = $this->createVariantForStore($this->storeB, $taxClass, 120.00, 50.0);
    }

    private function createVariantForStore(Store $store, TaxClass $taxClass, float $price, float $stock): ProductVariant
    {
        $category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $store->id,
        ]);
        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $store->id,
            'category_id' => $category->id,
            'tax_class_id' => $taxClass->id,
        ]);
        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $store->id,
        ]);

        return ProductVariant::factory()->withStock($stock)->create([
            'company_id' => $this->company->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => $price,
            'wholesale_enabled' => false,
        ]);
    }

    /**
     * @return array{invoice: SaleInvoice, item: SaleInvoiceItem}
     */
    private function createFinalizedInvoice(
        Store $store,
        ProductVariant $variant,
        float $qty = 5.0,
        float $unitPrice = 100.0,
        PaymentMethod $method = PaymentMethod::Cash,
    ): array {
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $store->id,
            'customer_id' => $this->customer->id,
            'status' => SaleInvoiceStatus::Finalized,
            'return_status' => SaleInvoiceReturnStatus::None,
            'payment_method' => $method,
            'subtotal' => $qty * $unitPrice,
            'total_before_tax' => $qty * $unitPrice,
            'total_tax_amount' => 0,
            'total_amount' => $qty * $unitPrice,
            'finalized_at' => now(),
            'finalized_by' => $this->managerA->id,
            'created_by' => $this->managerA->id,
        ]);

        $item = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $variant->id,
            'quantity' => $qty,
            'unit_price' => $unitPrice,
            'subtotal' => $qty * $unitPrice,
            'line_total_discount' => 0,
            'line_total' => $qty * $unitPrice,
        ]);

        return ['invoice' => $invoice, 'item' => $item];
    }

    private function createDraftReturn(
        Store $store,
        SaleInvoice $invoice,
        SaleInvoiceItem $originalItem,
        ProductVariant $variant,
        ?PaymentMethod $refundMethod = PaymentMethod::Cash,
        ?CashSource $refundCashSource = null,
        float $qty = 1.0,
        float $unitPrice = 100.0,
        ?User $creator = null,
    ): SaleReturnInvoice {
        $total = round($qty * $unitPrice, 2);

        $return = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $store->id,
            'customer_id' => $this->customer->id,
            'original_invoice_id' => $invoice->id,
            'status' => SaleReturnStatus::Draft,
            'refund_method' => $refundMethod,
            'refund_cash_source' => $refundCashSource,
            'items_refund_total' => $total,
            'extra_items_total' => 0.0,
            'total_refund_amount' => $total,
            'created_by' => ($creator ?? $this->managerA)->id,
        ]);

        SaleReturnInvoiceItem::factory()->create([
            'sale_return_invoice_id' => $return->id,
            'original_item_id' => $originalItem->id,
            'product_variant_id' => $variant->id,
            'quantity' => $qty,
            'unit_price' => $unitPrice,
            'effective_unit_refund' => $unitPrice,
            'item_refund_total' => $total,
        ]);

        return $return;
    }

    private function posCheckout(User $user, Store $store, ProductVariant $variant, float $qty = 1.0): SaleInvoice
    {
        $this->actingAs($user);

        return PosCheckoutService::make()->checkout(
            [
                CartItemDTO::fromArray([
                    'variant_id' => $variant->id,
                    'qty' => $qty,
                    'price_type' => PriceType::Retail->value,
                ]),
            ],
            CheckoutMetaDataDTO::fromArray([
                'company_id' => $this->company->id,
                'store_id' => $store->id,
                'payment_method' => PaymentMethod::Cash->value,
            ]),
            $user->id
        );
    }

    public function test_two_by_two_store_setting_matrix_isolates_pos_and_back_office_channels(): void
    {
        ['invoice' => $invoice, 'item' => $origItem] = $this->createFinalizedInvoice($this->storeA, $this->variantA, 10.0, 100.0);

        // Case 1: (pos=false, back_office=false) -> both succeed without open shift
        $this->storeA->update(['pos_require_open_shift' => false, 'back_office_require_open_shift' => false]);
        $posInv1 = $this->posCheckout($this->managerA, $this->storeA, $this->variantA, 1.0);
        $this->assertNull($posInv1->cash_shift_id);

        $ret1 = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, null, 1.0);
        SaleInvoiceService::make()->finalizeReturn($ret1, $this->managerA->id);
        $this->assertSame(SaleReturnStatus::Finalized, $ret1->fresh()->status);
        $this->assertNull($ret1->fresh()->cash_shift_id);
        $this->assertNull($ret1->fresh()->refund_cash_source);

        // Case 2: (pos=true, back_office=false) -> POS blocked, return succeeds without shift
        $this->storeA->update(['pos_require_open_shift' => true, 'back_office_require_open_shift' => false]);
        try {
            $this->posCheckout($this->managerA, $this->storeA, $this->variantA, 1.0);
            $this->fail('Expected POS checkout to be blocked when pos_require_open_shift is true.');
        } catch (CashShiftException $e) {
            $this->assertSame(__('cash_shift.open_shift_required'), $e->getMessage());
        }

        $ret2 = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, null, 1.0);
        SaleInvoiceService::make()->finalizeReturn($ret2, $this->managerA->id);
        $this->assertSame(SaleReturnStatus::Finalized, $ret2->fresh()->status);
        $this->assertNull($ret2->fresh()->cash_shift_id);

        // Case 3: (pos=false, back_office=true) -> POS succeeds (channel isolation!), return blocked
        $this->storeA->update(['pos_require_open_shift' => false, 'back_office_require_open_shift' => true]);
        $posInv3 = $this->posCheckout($this->managerA, $this->storeA, $this->variantA, 1.0);
        $this->assertNull($posInv3->cash_shift_id);

        // Saving a Draft return is always allowed even when back_office_require_open_shift = true
        $ret3 = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, CashSource::Drawer, 1.0);
        $this->assertSame(SaleReturnStatus::Draft, $ret3->status);

        try {
            SaleInvoiceService::make()->finalizeReturn($ret3, $this->managerA->id);
            $this->fail('Expected return finalization to be blocked when back_office_require_open_shift is true.');
        } catch (CashShiftException $e) {
            $this->assertSame(__('app.operation_failed'), $e->getTitle());
            $this->assertSame(__('cash_shift.back_office_open_shift_required'), $e->getMessage());
        }
        $this->assertSame(SaleReturnStatus::Draft, $ret3->fresh()->status);

        // Case 4: (pos=true, back_office=true) -> both blocked until shift opened, then both succeed
        $this->storeA->update(['pos_require_open_shift' => true, 'back_office_require_open_shift' => true]);
        try {
            $this->posCheckout($this->managerA, $this->storeA, $this->variantA, 1.0);
            $this->fail('Expected POS checkout blocked.');
        } catch (CashShiftException $e) {
            $this->assertSame(__('cash_shift.open_shift_required'), $e->getMessage());
        }
        try {
            SaleInvoiceService::make()->finalizeReturn($ret3, $this->managerA->id);
            $this->fail('Expected return finalize blocked.');
        } catch (CashShiftException $e) {
            $this->assertSame(__('cash_shift.back_office_open_shift_required'), $e->getMessage());
        }

        $this->actingAs($this->managerA);
        $shift = CashShiftService::make()->openShift($this->storeA->id, $this->managerA->id, 500.00);

        $posInv4 = $this->posCheckout($this->managerA, $this->storeA, $this->variantA, 1.0);
        SaleInvoiceService::make()->finalizeReturn($ret3, $this->managerA->id);

        $this->assertSame($shift->id, $posInv4->cash_shift_id);
        $this->assertSame($shift->id, $ret3->fresh()->cash_shift_id);
        $this->assertSame(SaleReturnStatus::Finalized, $ret3->fresh()->status);
    }

    public function test_drawer_store_safe_and_non_cash_returns_with_open_shift_and_n4_clearing(): void
    {
        $this->actingAs($this->managerA);
        $shift = CashShiftService::make()->openShift($this->storeA->id, $this->managerA->id, 400.00);
        ['invoice' => $invoice, 'item' => $origItem] = $this->createFinalizedInvoice($this->storeA, $this->variantA, 10.0, 100.0);
        $startingStock = (float) $this->variantA->fresh()->quantity;

        // 1. Cash + Drawer -> attaches shift, reduces expected cash, restocks inventory, syncs return status
        $drawerReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, CashSource::Drawer, 1.0, 100.0);
        SaleInvoiceService::make()->finalizeReturn($drawerReturn, $this->managerA->id);

        $drawerReturn->refresh();
        $this->assertSame($shift->id, $drawerReturn->cash_shift_id);
        $this->assertSame(CashSource::Drawer, $drawerReturn->refund_cash_source);
        $this->assertSame($startingStock + 1.0, (float) $this->variantA->fresh()->quantity);
        $this->assertSame(SaleInvoiceReturnStatus::PartiallyReturned, $invoice->fresh()->return_status);

        // 2. Cash + Store Safe -> attaches shift (audit), does NOT reduce expected cash
        $safeReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, CashSource::StoreSafe, 1.0, 100.0);
        SaleInvoiceService::make()->finalizeReturn($safeReturn, $this->managerA->id);

        $safeReturn->refresh();
        $this->assertSame($shift->id, $safeReturn->cash_shift_id);
        $this->assertSame(CashSource::StoreSafe, $safeReturn->refund_cash_source);

        // 3. Non-cash returns (card, mobile_wallet, instapay) -> force refund_cash_source = null even if stale (N4)
        $cardReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Card, CashSource::Drawer, 1.0, 100.0);
        $walletReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::MobileWallet, CashSource::StoreSafe, 1.0, 100.0);
        $instapayReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Instapay, CashSource::Drawer, 1.0, 100.0);

        foreach ([$cardReturn, $walletReturn, $instapayReturn] as $nonCashReturn) {
            SaleInvoiceService::make()->finalizeReturn($nonCashReturn, $this->managerA->id);
            $nonCashReturn->refresh();
            $this->assertSame($shift->id, $nonCashReturn->cash_shift_id);
            $this->assertNull($nonCashReturn->refund_cash_source);
        }

        $breakdown = CashShiftService::make()->getShiftBreakdown($shift);
        $this->assertSame(100.00, $breakdown['cash_refund_drawer']);
        $this->assertSame(100.00, $breakdown['cash_refund_store_safe']);
        $this->assertSame(100.00, $breakdown['card_refunds']);
        $this->assertSame(100.00, $breakdown['mobile_wallet_refunds']);
        $this->assertSame(100.00, $breakdown['instapay_refunds']);
        $this->assertSame(500.00, $breakdown['total_refunds']);
        $this->assertSame(5, $breakdown['returns_count']);
        $this->assertSame(300.00, $breakdown['expected_cash']); // 400 - 100 drawer refund only
    }

    public function test_cash_drafts_finalized_without_open_shift_always_clear_cash_source_to_null(): void
    {
        $this->storeA->update(['back_office_require_open_shift' => false]);
        ['invoice' => $invoice, 'item' => $origItem] = $this->createFinalizedInvoice($this->storeA, $this->variantA, 10.0, 100.0);
        $startingStock = (float) $this->variantA->fresh()->quantity;

        $this->actingAs($this->managerA);

        $drawerDraft = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, CashSource::Drawer, 1.0, 100.0);
        SaleInvoiceService::make()->finalizeReturn($drawerDraft, $this->managerA->id);
        $drawerDraft->refresh();
        $this->assertSame(SaleReturnStatus::Finalized, $drawerDraft->status);
        $this->assertNull($drawerDraft->cash_shift_id);
        $this->assertNull($drawerDraft->refund_cash_source);

        $safeDraft = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, CashSource::StoreSafe, 1.0, 100.0);
        SaleInvoiceService::make()->finalizeReturn($safeDraft, $this->managerA->id);
        $safeDraft->refresh();
        $this->assertSame(SaleReturnStatus::Finalized, $safeDraft->status);
        $this->assertNull($safeDraft->cash_shift_id);
        $this->assertNull($safeDraft->refund_cash_source);

        $nullSourceDraft = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, null, 1.0, 100.0);
        SaleInvoiceService::make()->finalizeReturn($nullSourceDraft, $this->managerA->id);
        $nullSourceDraft->refresh();
        $this->assertSame(SaleReturnStatus::Finalized, $nullSourceDraft->status);
        $this->assertNull($nullSourceDraft->cash_shift_id);
        $this->assertNull($nullSourceDraft->refund_cash_source);

        $this->assertSame($startingStock + 3.0, (float) $this->variantA->fresh()->quantity);
        $this->assertSame(SaleInvoiceReturnStatus::PartiallyReturned, $invoice->fresh()->return_status);
    }

    public function test_finalize_return_rejects_null_refund_method_with_and_without_open_shift(): void
    {
        ['invoice' => $invoice, 'item' => $origItem] = $this->createFinalizedInvoice($this->storeA, $this->variantA, 5.0, 100.0);
        $startingStock = (float) $this->variantA->fresh()->quantity;

        $nullMethodDraft = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, null, null, 1.0, 100.0);

        $this->actingAs($this->managerA);

        // 1. Without an open shift
        try {
            SaleInvoiceService::make()->finalizeReturn($nullMethodDraft, $this->managerA->id);
            $this->fail('Expected SaleReturnException for null refund_method without open shift.');
        } catch (SaleReturnException $e) {
            $this->assertSame(__('sale_return.finalize_failed'), $e->getTitle());
            $this->assertSame(__('sale_return.refund_method_required'), $e->getMessage());
        }

        $nullMethodDraft->refresh();
        $this->assertSame(SaleReturnStatus::Draft, $nullMethodDraft->status);
        $this->assertSame($startingStock, (float) $this->variantA->fresh()->quantity);

        // 2. With an open shift
        CashShiftService::make()->openShift($this->storeA->id, $this->managerA->id, 200.00);
        try {
            SaleInvoiceService::make()->finalizeReturn($nullMethodDraft, $this->managerA->id);
            $this->fail('Expected SaleReturnException for null refund_method with open shift.');
        } catch (SaleReturnException $e) {
            $this->assertSame(__('sale_return.refund_method_required'), $e->getMessage());
        }

        $nullMethodDraft->refresh();
        $this->assertSame(SaleReturnStatus::Draft, $nullMethodDraft->status);
        $this->assertNull($nullMethodDraft->cash_shift_id);
        $this->assertSame($startingStock, (float) $this->variantA->fresh()->quantity);
        $this->assertSame(SaleInvoiceReturnStatus::None, $invoice->fresh()->return_status);
    }

    public function test_finalize_return_rejects_unfinalized_draft_original_invoice(): void
    {
        $draftOriginal = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'customer_id' => $this->customer->id,
            'status' => SaleInvoiceStatus::Draft,
            'payment_method' => PaymentMethod::Cash,
        ]);
        $draftItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $draftOriginal->id,
            'product_variant_id' => $this->variantA->id,
            'quantity' => 3.0,
            'unit_price' => 100.0,
            'subtotal' => 300.0,
            'line_total' => 300.0,
        ]);
        $startingStock = (float) $this->variantA->fresh()->quantity;

        $this->actingAs($this->managerA);
        $shift = CashShiftService::make()->openShift($this->storeA->id, $this->managerA->id, 200.00);
        $returnDraft = $this->createDraftReturn($this->storeA, $draftOriginal, $draftItem, $this->variantA, PaymentMethod::Cash, CashSource::Drawer, 1.0, 100.0);

        try {
            SaleInvoiceService::make()->finalizeReturn($returnDraft, $this->managerA->id);
            $this->fail('Expected SaleReturnException when original invoice is still Draft.');
        } catch (SaleReturnException $e) {
            $this->assertSame(__('sale_return.finalize_failed'), $e->getTitle());
            $this->assertSame(__('sale_return.original_invoice_not_finalized'), $e->getMessage());
        }

        $returnDraft->refresh();
        $this->assertSame(SaleReturnStatus::Draft, $returnDraft->status);
        $this->assertNull($returnDraft->cash_shift_id);
        $this->assertSame($startingStock, (float) $this->variantA->fresh()->quantity);
        $this->assertSame(200.00, CashShiftService::make()->getShiftBreakdown($shift)['expected_cash']);
    }

    public function test_n10_cash_draft_with_null_cash_source_blocks_strictly_when_finalizer_has_open_shift(): void
    {
        $this->actingAs($this->managerA);
        CashShiftService::make()->openShift($this->storeA->id, $this->managerA->id, 200.00);
        ['invoice' => $invoice, 'item' => $origItem] = $this->createFinalizedInvoice($this->storeA, $this->variantA, 5.0, 100.0);
        $startingStock = (float) $this->variantA->fresh()->quantity;

        $nullSourceDraft = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, null, 1.0, 100.0);

        try {
            SaleInvoiceService::make()->finalizeReturn($nullSourceDraft, $this->managerA->id);
            $this->fail('Expected N10 CashShiftException when cash draft with null cash source is finalized with an open shift.');
        } catch (CashShiftException $e) {
            $this->assertSame(__('sale_return.cash_source_required_for_open_shift'), $e->getMessage());
        }

        // Full rollback verification
        $nullSourceDraft->refresh();
        $this->assertSame(SaleReturnStatus::Draft, $nullSourceDraft->status);
        $this->assertNull($nullSourceDraft->cash_shift_id);
        $this->assertSame($startingStock, (float) $this->variantA->fresh()->quantity);
        $this->assertSame(SaleInvoiceReturnStatus::None, $invoice->fresh()->return_status);
    }

    public function test_n6_cross_user_draft_finalization_attaches_finalizers_own_shift_and_never_creators(): void
    {
        ['invoice' => $invoice, 'item' => $origItem] = $this->createFinalizedInvoice($this->storeA, $this->variantA, 5.0, 100.0);

        // Cashier opens a shift and creates a drawer draft
        $this->actingAs($this->cashierA);
        $cashierShift = CashShiftService::make()->openShift($this->storeA->id, $this->cashierA->id, 300.00);
        $draft = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, CashSource::Drawer, 1.0, 100.0, $this->cashierA);

        // Manager WITHOUT open shift finalizes Cashier's drawer draft -> succeeds unlinked & clears cash source (Cashier's shift untouched)
        $this->actingAs($this->managerA);
        SaleInvoiceService::make()->finalizeReturn($draft, $this->managerA->id);
        $draft->refresh();
        $this->assertSame(SaleReturnStatus::Finalized, $draft->status);
        $this->assertNull($draft->cash_shift_id);
        $this->assertNull($draft->refund_cash_source);
        $this->assertSame(300.00, CashShiftService::make()->getShiftBreakdown($cashierShift)['expected_cash']);

        // Second draft finalized while Manager HAS their own shift -> attaches Manager's shift, Cashier's shift still untouched
        $draft2 = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, CashSource::Drawer, 1.0, 100.0, $this->cashierA);
        $managerShift = CashShiftService::make()->openShift($this->storeA->id, $this->managerA->id, 500.00);
        SaleInvoiceService::make()->finalizeReturn($draft2, $this->managerA->id);

        $this->assertSame($managerShift->id, $draft2->fresh()->cash_shift_id);
        $this->assertSame(300.00, CashShiftService::make()->getShiftBreakdown($cashierShift)['expected_cash']);
        $this->assertSame(400.00, CashShiftService::make()->getShiftBreakdown($managerShift)['expected_cash']);
    }

    public function test_company_admin_multi_store_isolation_and_no_exemption_rule(): void
    {
        $this->storeA->update(['back_office_require_open_shift' => true]);
        $this->storeB->update(['back_office_require_open_shift' => true]);

        ['invoice' => $invoiceA, 'item' => $itemA] = $this->createFinalizedInvoice($this->storeA, $this->variantA, 5.0, 100.0);
        ['invoice' => $invoiceB, 'item' => $itemB] = $this->createFinalizedInvoice($this->storeB, $this->variantB, 5.0, 120.0);

        $this->actingAs($this->admin);
        $shiftA = CashShiftService::make()->openShift($this->storeA->id, $this->admin->id, 500.00);

        // Store A return attaches Shift A cleanly
        $returnA = $this->createDraftReturn($this->storeA, $invoiceA, $itemA, $this->variantA, PaymentMethod::Cash, CashSource::Drawer, 1.0, 100.0, $this->admin);
        SaleInvoiceService::make()->finalizeReturn($returnA, $this->admin->id);
        $this->assertSame($shiftA->id, $returnA->fresh()->cash_shift_id);
        $this->assertSame(400.00, CashShiftService::make()->getShiftBreakdown($shiftA)['expected_cash']);

        // Store B (back_office_require_open_shift = true) blocks Admin because Shift A is NEVER reused
        $returnBDrawer = $this->createDraftReturn($this->storeB, $invoiceB, $itemB, $this->variantB, PaymentMethod::Cash, CashSource::Drawer, 1.0, 120.0, $this->admin);
        try {
            SaleInvoiceService::make()->finalizeReturn($returnBDrawer, $this->admin->id);
            $this->fail('Expected Store B return to be blocked when Admin has no shift in Store B.');
        } catch (CashShiftException $e) {
            $this->assertSame(__('cash_shift.back_office_open_shift_required'), $e->getMessage());
        }

        // Disable Store B setting: drawer draft finalizes unlinked with refund_cash_source cleared to null
        $this->storeB->update(['back_office_require_open_shift' => false]);
        SaleInvoiceService::make()->finalizeReturn($returnBDrawer, $this->admin->id);
        $returnBDrawer->refresh();
        $this->assertSame(SaleReturnStatus::Finalized, $returnBDrawer->status);
        $this->assertNull($returnBDrawer->cash_shift_id);
        $this->assertNull($returnBDrawer->refund_cash_source);

        $returnBNull = $this->createDraftReturn($this->storeB, $invoiceB, $itemB, $this->variantB, PaymentMethod::Cash, null, 1.0, 120.0, $this->admin);
        SaleInvoiceService::make()->finalizeReturn($returnBNull, $this->admin->id);
        $this->assertSame(SaleReturnStatus::Finalized, $returnBNull->fresh()->status);
        $this->assertNull($returnBNull->fresh()->cash_shift_id);
        $this->assertNull($returnBNull->fresh()->refund_cash_source);
    }

    public function test_large_refund_negative_expected_cash_zero_amount_legacy_null_and_idempotency(): void
    {
        $this->actingAs($this->managerA);
        $shift = CashShiftService::make()->openShift($this->storeA->id, $this->managerA->id, 100.00);
        ['invoice' => $invoice, 'item' => $origItem] = $this->createFinalizedInvoice($this->storeA, $this->variantA, 5.0, 250.0);

        // D10: Refund (250) larger than drawer cash (100) -> allowed, expected_cash = -150, actual 0 -> variance +150
        $largeReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, CashSource::Drawer, 1.0, 250.0);
        SaleInvoiceService::make()->finalizeReturn($largeReturn, $this->managerA->id);

        // Zero-amount return via extra subtraction
        $zeroReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, CashSource::Drawer, 1.0, 100.0);
        SaleReturnExtraItem::create([
            'sale_return_invoice_id' => $zeroReturn->id,
            'name' => 'Full restocking fee',
            'action_type' => ExtraItemActionType::Subtraction,
            'amount' => 100.00,
        ]);
        SaleInvoiceService::make()->recalculateReturnTotals($zeroReturn);
        $this->assertSame('0.00', $zeroReturn->fresh()->total_refund_amount);
        SaleInvoiceService::make()->finalizeReturn($zeroReturn, $this->managerA->id);

        // Null refund_method draft is rejected unconditionally even during an open shift
        $nullMethodReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, null, null, 1.0, 50.0);
        try {
            SaleInvoiceService::make()->finalizeReturn($nullMethodReturn, $this->managerA->id);
            $this->fail('Expected null refund_method draft to be rejected.');
        } catch (SaleReturnException $e) {
            $this->assertSame(__('sale_return.refund_method_required'), $e->getMessage());
        }
        $this->assertSame(SaleReturnStatus::Draft, $nullMethodReturn->fresh()->status);
        $this->assertNull($nullMethodReturn->fresh()->cash_shift_id);

        $closed = CashShiftService::make()->closeShift($shift, $this->managerA->id, 0.00);
        $this->assertSame(CashShiftStatus::Closed, $closed->status);
        $this->assertSame('-150.00', $closed->expected_cash);
        $this->assertSame('150.00', $closed->variance);

        // Idempotency even after shift is closed and back_office_require_open_shift = true
        $this->storeA->update(['back_office_require_open_shift' => true]);
        $stockAfterClose = (float) $this->variantA->fresh()->quantity;
        SaleInvoiceService::make()->finalizeReturn($largeReturn, $this->managerA->id);
        $this->assertSame($shift->id, $largeReturn->fresh()->cash_shift_id);
        $this->assertSame($stockAfterClose, (float) $this->variantA->fresh()->quantity);

        // New draft finalized AFTER shift close fails cleanly without altering the closed shift
        $lateReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, CashSource::Drawer, 1.0, 50.0);
        try {
            SaleInvoiceService::make()->finalizeReturn($lateReturn, $this->managerA->id);
            $this->fail('Expected finalize after shift close to fail.');
        } catch (CashShiftException $e) {
            $this->assertSame(__('cash_shift.back_office_open_shift_required'), $e->getMessage());
        }
        $this->assertSame('-150.00', $closed->fresh()->expected_cash);
    }

    public function test_filter_by_cash_shift_scope_isolates_sale_return_records(): void
    {
        $this->actingAs($this->managerA);

        $shiftOne = CashShiftService::make()->openShift($this->storeA->id, $this->managerA->id, 100.00);
        ['invoice' => $invoice, 'item' => $origItem] = $this->createFinalizedInvoice($this->storeA, $this->variantA, 10.0, 50.0);

        $returnOne = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, CashSource::Drawer, 1.0, 50.0);
        SaleInvoiceService::make()->finalizeReturn($returnOne, $this->managerA->id);

        CashShiftService::make()->closeShift($shiftOne, $this->managerA->id, 50.00);

        $shiftTwo = CashShiftService::make()->openShift($this->storeA->id, $this->managerA->id, 100.00);
        $returnTwo = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Card, null, 1.0, 50.0);
        SaleInvoiceService::make()->finalizeReturn($returnTwo, $this->managerA->id);

        CashShiftService::make()->closeShift($shiftTwo, $this->managerA->id, 100.00);

        $shiftlessReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, null, 1.0, 50.0);
        SaleInvoiceService::make()->finalizeReturn($shiftlessReturn, $this->managerA->id);

        $shiftOneIds = SaleReturnInvoice::query()
            ->filterByCashShift($shiftOne->id)
            ->pluck('id')
            ->all();

        $shiftTwoIds = SaleReturnInvoice::query()
            ->filterByCashShift($shiftTwo->id)
            ->pluck('id')
            ->all();

        $this->assertSame([$returnOne->id], $shiftOneIds);
        $this->assertSame([$returnTwo->id], $shiftTwoIds);
    }

    public function test_get_shift_breakdown_logs_warnings_for_unrecognized_values_and_computes_exact_totals(): void
    {
        $this->actingAs($this->managerA);

        $shift = CashShiftService::make()->openShift($this->storeA->id, $this->managerA->id, 100.00);

        // Cash sale + Card sale + unrecognized raw payment_method sale
        SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'customer_id' => $this->customer->id,
            'cash_shift_id' => $shift->id,
            'status' => SaleInvoiceStatus::Finalized,
            'payment_method' => PaymentMethod::Cash,
            'total_amount' => 200.00,
            'finalized_at' => now(),
            'finalized_by' => $this->managerA->id,
            'created_by' => $this->managerA->id,
        ]);
        SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'customer_id' => $this->customer->id,
            'cash_shift_id' => $shift->id,
            'status' => SaleInvoiceStatus::Finalized,
            'payment_method' => PaymentMethod::Card,
            'total_amount' => 80.00,
            'finalized_at' => now(),
            'finalized_by' => $this->managerA->id,
            'created_by' => $this->managerA->id,
        ]);
        $weirdSale = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'customer_id' => $this->customer->id,
            'cash_shift_id' => $shift->id,
            'status' => SaleInvoiceStatus::Finalized,
            'payment_method' => PaymentMethod::Cash,
            'total_amount' => 15.00,
            'finalized_at' => now(),
            'finalized_by' => $this->managerA->id,
            'created_by' => $this->managerA->id,
        ]);
        DB::table('sale_invoices')->where('id', $weirdSale->id)->update(['payment_method' => 'legacy_crypto']);

        // Cash in + Cash drop + unrecognized raw movement type
        CashMovement::query()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'cash_shift_id' => $shift->id,
            'user_id' => $this->managerA->id,
            'type' => CashMovementType::CashIn,
            'amount' => 50.00,
            'reason' => 'Float top-up',
        ]);
        CashMovement::query()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'cash_shift_id' => $shift->id,
            'user_id' => $this->managerA->id,
            'type' => CashMovementType::CashDrop,
            'amount' => 30.00,
            'reason' => 'Mid-day drop',
        ]);
        $weirdMovement = CashMovement::query()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'cash_shift_id' => $shift->id,
            'user_id' => $this->managerA->id,
            'type' => CashMovementType::CashIn,
            'amount' => 10.00,
            'reason' => 'Legacy',
        ]);
        DB::table('cash_movements')->where('id', $weirdMovement->id)->update(['type' => 'legacy_adjustment']);

        // Returns across drawer, store safe, card, mobile wallet, instapay, missing cash source, and unrecognized refund method
        ['invoice' => $invoice, 'item' => $origItem] = $this->createFinalizedInvoice($this->storeA, $this->variantA, 20.0, 100.0);

        $drawerReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, CashSource::Drawer, 1.0, 40.0);
        SaleInvoiceService::make()->finalizeReturn($drawerReturn, $this->managerA->id);

        $safeReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, CashSource::StoreSafe, 1.0, 25.0);
        SaleInvoiceService::make()->finalizeReturn($safeReturn, $this->managerA->id);

        $cardReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Card, null, 1.0, 20.0);
        SaleInvoiceService::make()->finalizeReturn($cardReturn, $this->managerA->id);

        $walletReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::MobileWallet, null, 1.0, 12.5);
        SaleInvoiceService::make()->finalizeReturn($walletReturn, $this->managerA->id);

        $instapayReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Instapay, null, 1.0, 7.5);
        SaleInvoiceService::make()->finalizeReturn($instapayReturn, $this->managerA->id);

        $missingSourceReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Cash, CashSource::Drawer, 1.0, 5.0);
        SaleInvoiceService::make()->finalizeReturn($missingSourceReturn, $this->managerA->id);
        DB::table('sale_return_invoices')->where('id', $missingSourceReturn->id)->update(['refund_cash_source' => null]);

        $weirdReturn = $this->createDraftReturn($this->storeA, $invoice, $origItem, $this->variantA, PaymentMethod::Card, null, 1.0, 9.0);
        SaleInvoiceService::make()->finalizeReturn($weirdReturn, $this->managerA->id);
        DB::table('sale_return_invoices')->where('id', $weirdReturn->id)->update(['refund_method' => 'legacy_voucher']);

        $loggedMessages = [];
        Log::shouldReceive('warning')
            ->times(4)
            ->andReturnUsing(function (string $message) use (&$loggedMessages): void {
                $loggedMessages[] = $message;
            });

        $breakdown = CashShiftService::make()->getShiftBreakdown($shift);

        $this->assertSame(100.0, $breakdown['opening_float']);
        $this->assertSame(200.0, $breakdown['cash_sales']);
        $this->assertSame(80.0, $breakdown['card_sales']);
        $this->assertSame(295.0, $breakdown['total_sales']);
        $this->assertSame(3, $breakdown['invoices_count']);
        $this->assertSame(50.0, $breakdown['cash_in']);
        $this->assertSame(30.0, $breakdown['cash_drop']);
        $this->assertSame(20.0, $breakdown['net_cash_movements']);
        $this->assertSame(3, $breakdown['movements_count']);
        $this->assertSame(40.0, $breakdown['cash_refund_drawer']);
        $this->assertSame(25.0, $breakdown['cash_refund_store_safe']);
        $this->assertSame(20.0, $breakdown['card_refunds']);
        $this->assertSame(12.5, $breakdown['mobile_wallet_refunds']);
        $this->assertSame(7.5, $breakdown['instapay_refunds']);
        $this->assertSame(119.0, $breakdown['total_refunds']);
        $this->assertSame(7, $breakdown['returns_count']);
        // Expected cash: 100 float + 200 cash sales + 50 cash in - 30 cash drop - 40 drawer refund = 280
        $this->assertSame(280.0, $breakdown['expected_cash']);

        $this->assertContains('Unrecognized payment_method encountered in CashShiftService::getShiftBreakdown', $loggedMessages);
        $this->assertContains('Unrecognized cash_movement type encountered in CashShiftService::getShiftBreakdown', $loggedMessages);
        $this->assertContains('Unrecognized or missing refund_cash_source encountered in CashShiftService::getShiftBreakdown', $loggedMessages);
        $this->assertContains('Unrecognized refund_method encountered in CashShiftService::getShiftBreakdown', $loggedMessages);
    }
}
