<?php

namespace Tests\Feature;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\DTOs\Checkout\CartItemDTO;
use App\DTOs\Checkout\CheckoutMetaDataDTO;
use App\Enums\CashSource;
use App\Enums\MovementType;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\Roles;
use App\Enums\SaleChannel;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SaleReturnStatus;
use App\Exceptions\CashShiftException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\SaleInvoiceException;
use App\Exceptions\SaleReturnException;
use App\Models\Company;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceItem;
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
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class SaleInvoiceServiceTest extends TestCase
{
    use RefreshDatabase;

    private SaleInvoiceService $service;

    private User $user;

    private Store $store;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(SaleInvoiceService::class);

        $company = Company::factory()->create(['is_active' => true]);
        $this->store = Store::factory()->create(['company_id' => $company->id]);

        $this->user = User::factory()->create([
            'company_id' => $company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);

        $category = ProductCategory::factory()->create([
            'company_id' => $company->id,
            'store_id' => $this->store->id,
        ]);

        $taxClass = TaxClass::factory()->create([
            'company_id' => $company->id,
        ]);

        $product = Product::factory()->create([
            'company_id' => $company->id,
            'store_id' => $this->store->id,
            'category_id' => $category->id,
            'tax_class_id' => $taxClass->id,
        ]);

        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $company->id,
            'store_id' => $this->store->id,
        ]);

        $this->variant = ProductVariant::factory()->withStock(100)->create([
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 15.00,
        ]);

        $this->actingAs($this->user);
    }

    public function test_recalculate_totals_computes_correct_financials(): void
    {
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->user->company_id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        $item = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 2.000,
            'unit_price' => 10.0000,
            'subtotal' => 0.00,
            'tax_rate' => 15.00, // input rate
            'tax_amount' => 0.00,
            'line_total' => 0.00,
        ]);

        $this->service->recalculateTotals($invoice);

        $item->refresh();
        $invoice->refresh();

        // Subtotal = 2 * 15.00 = 30.00. Tax rate is forced to 0 for MVP as per SaleInvoiceService.php.
        $this->assertEquals(30.00, (float) $item->subtotal);
        $this->assertEquals(0.00, (float) $item->tax_rate);
        $this->assertEquals(0.00, (float) $item->tax_amount);
        $this->assertEquals(30.00, (float) $item->line_total);

        $this->assertEquals(30.00, (float) $invoice->subtotal);
        $this->assertEquals(30.00, (float) $invoice->total_before_tax);
        $this->assertEquals(0.00, (float) $invoice->total_tax_amount);
        $this->assertEquals(30.00, (float) $invoice->total_amount);
    }

    public function test_finalize_deducts_stock_and_locks_invoice(): void
    {
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->user->company_id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
            'payment_method' => PaymentMethod::Cash,
        ]);

        SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 10.000,
            'unit_price' => 15.0000,
            'subtotal' => 150.00,
            'tax_rate' => 0.00,
            'tax_amount' => 0.00,
            'line_total' => 150.00,
        ]);

        $this->service->finalize($invoice);

        $invoice->refresh();
        $this->variant->refresh();

        // Verify status & payment method
        $this->assertEquals(SaleInvoiceStatus::Finalized, $invoice->status);
        $this->assertEquals(PaymentMethod::Cash, $invoice->payment_method);
        $this->assertNotNull($invoice->finalized_at);
        $this->assertEquals($this->user->id, $invoice->finalized_by);

        // Verify stock deducted
        $this->assertEquals(90.0, (float) $this->variant->quantity);

        // Verify movement recorded
        $movement = InventoryMovement::where([
            'reference_type' => SaleInvoice::class,
            'reference_id' => $invoice->id,
        ])->first();

        $this->assertNotNull($movement);
        $this->assertEquals(MovementType::Sale, $movement->type);
        $this->assertEquals(10.0, (float) $movement->quantity);
        $this->assertEquals($this->store->id, $movement->store_id);
    }

    public function test_finalize_fails_when_no_items(): void
    {
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->user->company_id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
            'payment_method' => PaymentMethod::Cash,
        ]);

        $this->expectException(SaleInvoiceException::class);
        $this->expectExceptionMessage(__('sale_invoice.no_items_or_extras'));

        $this->service->finalize($invoice);
    }

    public function test_finalize_fails_when_insufficient_stock(): void
    {
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->user->company_id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
            'payment_method' => PaymentMethod::Cash,
        ]);

        // Attempting to sell 150.00 when stock is 100
        SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 150.000,
            'unit_price' => 15.0000,
            'subtotal' => 2250.00,
            'tax_rate' => 0.00,
            'tax_amount' => 0.00,
            'line_total' => 2250.00,
        ]);

        $this->expectException(InsufficientStockException::class);

        try {
            $this->service->finalize($invoice);
        } finally {
            $invoice->refresh();
            $this->variant->refresh();

            // Verify invoice remains Draft
            $this->assertEquals(SaleInvoiceStatus::Draft, $invoice->status);
            $this->assertNull($invoice->finalized_at);

            // Verify stock is still 100 (rollback)
            $this->assertEquals(100.0, (float) $this->variant->quantity);
        }
    }

    public function test_finalize_fails_when_item_variant_belongs_to_different_store(): void
    {
        $otherStore = Store::factory()->create(['company_id' => $this->user->company_id]);

        $otherProduct = Product::factory()->create([
            'company_id' => $this->user->company_id,
            'store_id' => $otherStore->id,
        ]);

        $otherVariant = ProductVariant::factory()->withStock(100)->create([
            'company_id' => $this->user->company_id,
            'store_id' => $otherStore->id,
            'product_id' => $otherProduct->id,
        ]);

        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->user->company_id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
            'payment_method' => PaymentMethod::Cash,
        ]);

        SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $otherVariant->id,
            'quantity' => 5.000,
            'unit_price' => 10.0000,
            'subtotal' => 50.00,
            'tax_rate' => 0.00,
            'tax_amount' => 0.00,
            'line_total' => 50.00,
        ]);

        $this->expectException(SaleInvoiceException::class);
        $this->expectExceptionMessage(__('sale_invoice.product_wrong_store'));

        $this->service->finalize($invoice);
    }

    public function test_recalculate_totals_throws_when_wholesale_quantity_is_below_threshold(): void
    {
        $wholesaleVariant = ProductVariant::factory()->withStock(50)->create([
            'product_id' => $this->variant->product_id,
            'uom_id' => $this->variant->uom_id,
            'retail_price' => 20.00,
            'wholesale_price' => 12.00,
            'wholesale_enabled' => true,
            'wholesale_is_price_negotiable' => true,
            'min_wholesale_price' => 10.00,
            'wholesale_qty_threshold' => 10,
        ]);

        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->user->company_id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $wholesaleVariant->id,
            'quantity' => 5.000,
            'unit_price' => 12.0000,
            'price_type' => PriceType::Wholesale,
            'subtotal' => 0.00,
            'line_total' => 0.00,
        ]);

        $this->expectException(SaleInvoiceException::class);
        $this->expectExceptionMessage(__('sale_invoice.wholesale_min_qty_breached', [
            'item' => $wholesaleVariant->full_qualified_name,
            'min' => 10,
        ]));

        $this->service->recalculateTotals($invoice);
    }

    public function test_recalculate_totals_succeeds_when_wholesale_quantity_meets_or_exceeds_threshold(): void
    {
        $wholesaleVariant = ProductVariant::factory()->withStock(50)->create([
            'product_id' => $this->variant->product_id,
            'uom_id' => $this->variant->uom_id,
            'retail_price' => 20.00,
            'wholesale_price' => 12.00,
            'wholesale_enabled' => true,
            'wholesale_is_price_negotiable' => true,
            'min_wholesale_price' => 10.00,
            'wholesale_qty_threshold' => 10,
        ]);

        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->user->company_id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        $item = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $wholesaleVariant->id,
            'quantity' => 10.000,
            'unit_price' => 12.0000,
            'price_type' => PriceType::Wholesale,
            'subtotal' => 0.00,
            'line_total' => 0.00,
        ]);

        $this->service->recalculateTotals($invoice);

        $item->refresh();
        $invoice->refresh();

        $this->assertEquals(120.00, (float) $item->subtotal);
        $this->assertEquals(120.00, (float) $item->line_total);
        $this->assertEquals(120.00, (float) $invoice->total_amount);
    }

    public function test_recalculate_totals_succeeds_when_retail_item_quantity_is_below_wholesale_threshold(): void
    {
        $wholesaleVariant = ProductVariant::factory()->withStock(50)->create([
            'product_id' => $this->variant->product_id,
            'uom_id' => $this->variant->uom_id,
            'retail_price' => 20.00,
            'wholesale_price' => 12.00,
            'wholesale_enabled' => true,
            'wholesale_qty_threshold' => 10,
        ]);

        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->user->company_id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        $item = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $wholesaleVariant->id,
            'quantity' => 2.000,
            'unit_price' => 20.0000,
            'price_type' => PriceType::Retail,
            'subtotal' => 0.00,
            'line_total' => 0.00,
        ]);

        $this->service->recalculateTotals($invoice);

        $item->refresh();
        $invoice->refresh();

        $this->assertEquals(40.00, (float) $item->subtotal);
        $this->assertEquals(40.00, (float) $invoice->total_amount);
    }

    public function test_recalculate_totals_succeeds_when_wholesale_variant_has_no_threshold(): void
    {
        $wholesaleVariant = ProductVariant::factory()->withStock(50)->create([
            'product_id' => $this->variant->product_id,
            'uom_id' => $this->variant->uom_id,
            'retail_price' => 20.00,
            'wholesale_price' => 12.00,
            'wholesale_enabled' => true,
            'wholesale_qty_threshold' => 0,
        ]);

        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->user->company_id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        $item = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $wholesaleVariant->id,
            'quantity' => 1.000,
            'unit_price' => 12.0000,
            'price_type' => PriceType::Wholesale,
            'subtotal' => 0.00,
            'line_total' => 0.00,
        ]);

        $this->service->recalculateTotals($invoice);

        $item->refresh();
        $invoice->refresh();

        $this->assertEquals(12.00, (float) $item->subtotal);
        $this->assertEquals(12.00, (float) $invoice->total_amount);
    }

    private function createDraftSaleInvoice(
        Store $store,
        ProductVariant $variant,
        float $qty = 2.0,
        float $unitPrice = 15.0,
        PaymentMethod $method = PaymentMethod::Cash,
        ?User $creator = null,
    ): SaleInvoice {
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $store->company_id,
            'store_id' => $store->id,
            'status' => SaleInvoiceStatus::Draft,
            'payment_method' => $method,
            'subtotal' => $qty * $unitPrice,
            'total_before_tax' => $qty * $unitPrice,
            'total_tax_amount' => 0,
            'total_amount' => $qty * $unitPrice,
            'created_by' => ($creator ?? $this->user)->id,
        ]);

        SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $variant->id,
            'quantity' => $qty,
            'unit_price' => $unitPrice,
            'subtotal' => $qty * $unitPrice,
            'line_total' => $qty * $unitPrice,
        ]);

        return $invoice;
    }

    public function test_back_office_finalize_attaches_open_shift_and_updates_shift_breakdown(): void
    {
        $cashShiftService = CashShiftService::make();
        $shift = $cashShiftService->openShift($this->store->id, $this->user->id, 200.00);

        $cashInvoice = $this->createDraftSaleInvoice($this->store, $this->variant, 4.0, 25.0, PaymentMethod::Cash);
        $cardInvoice = $this->createDraftSaleInvoice($this->store, $this->variant, 2.0, 40.0, PaymentMethod::Card);

        // Default channel is SaleChannel::BackOffice
        $this->service->finalize($cashInvoice);
        $this->service->finalize($cardInvoice);

        $this->assertSame($shift->id, $cashInvoice->fresh()->cash_shift_id);
        $this->assertSame($shift->id, $cardInvoice->fresh()->cash_shift_id);

        $breakdown = $cashShiftService->getShiftBreakdown($shift);
        $this->assertSame(100.00, $breakdown['cash_sales']);
        $this->assertSame(80.00, $breakdown['card_sales']);
        $this->assertSame(180.00, $breakdown['total_sales']);
        $this->assertSame(2, $breakdown['invoices_count']);
        $this->assertSame(300.00, $breakdown['expected_cash']);
    }

    public function test_back_office_finalize_blocks_without_shift_when_required_and_rolls_back_stock(): void
    {
        $this->store->update([
            'pos_require_open_shift' => false,
            'back_office_require_open_shift' => true,
        ]);

        $startingStock = (float) $this->variant->fresh()->quantity;
        $invoice = $this->createDraftSaleInvoice($this->store, $this->variant, 3.0, 15.0, PaymentMethod::Cash);

        try {
            $this->service->finalize($invoice, SaleChannel::BackOffice, $this->user->id);
            $this->fail('Expected CashShiftException when back_office_require_open_shift is true and no shift is open.');
        } catch (CashShiftException $e) {
            $this->assertSame(__('cash_shift.back_office_open_shift_required'), $e->getMessage());
        }

        // Full rollback verification
        $invoice->refresh();
        $this->assertSame(SaleInvoiceStatus::Draft, $invoice->status);
        $this->assertNull($invoice->cash_shift_id);
        $this->assertSame($startingStock, (float) $this->variant->fresh()->quantity);
        $this->assertSame(0, InventoryMovement::query()->where('reference_id', $invoice->id)->count());
    }

    public function test_back_office_and_pos_channels_are_strictly_isolated_for_open_shift_rules(): void
    {
        // Case 1: pos=true, back_office=false -> back-office finalize succeeds unlinked without shift
        $this->store->update([
            'pos_require_open_shift' => true,
            'back_office_require_open_shift' => false,
        ]);
        $backOfficeInvoice = $this->createDraftSaleInvoice($this->store, $this->variant, 1.0, 15.0, PaymentMethod::Cash);
        $this->service->finalize($backOfficeInvoice, SaleChannel::BackOffice, $this->user->id);
        $this->assertSame(SaleInvoiceStatus::Finalized, $backOfficeInvoice->fresh()->status);
        $this->assertNull($backOfficeInvoice->fresh()->cash_shift_id);

        // Case 2: pos=false, back_office=true -> POS checkout succeeds (ignores back_office rule)
        $this->store->update([
            'pos_require_open_shift' => false,
            'back_office_require_open_shift' => true,
        ]);
        $posInvoice = PosCheckoutService::make()->checkout(
            [
                CartItemDTO::fromArray([
                    'variant_id' => $this->variant->id,
                    'qty' => 1.0,
                    'price_type' => PriceType::Retail->value,
                ]),
            ],
            CheckoutMetaDataDTO::fromArray([
                'company_id' => $this->user->company_id,
                'store_id' => $this->store->id,
                'payment_method' => PaymentMethod::Cash->value,
            ]),
            $this->user->id
        );
        $this->assertSame(SaleInvoiceStatus::Finalized, $posInvoice->status);
        $this->assertNull($posInvoice->cash_shift_id);

        // Case 3: SaleChannel::Pos preserves pre-assigned cash_shift_id
        $shift = CashShiftService::make()->openShift($this->store->id, $this->user->id, 100.00);
        $prelinkedPosDraft = $this->createDraftSaleInvoice($this->store, $this->variant, 1.0, 15.0, PaymentMethod::Cash);
        $prelinkedPosDraft->update(['cash_shift_id' => $shift->id]);
        $this->service->finalize($prelinkedPosDraft, SaleChannel::Pos, $this->user->id);
        $this->assertSame($shift->id, $prelinkedPosDraft->fresh()->cash_shift_id);
    }

    public function test_back_office_finalize_is_idempotent_after_shift_close_and_does_not_double_deduct(): void
    {
        $this->store->update(['back_office_require_open_shift' => true]);
        $cashShiftService = CashShiftService::make();
        $shift = $cashShiftService->openShift($this->store->id, $this->user->id, 100.00);

        $invoice = $this->createDraftSaleInvoice($this->store, $this->variant, 2.0, 15.0, PaymentMethod::Cash);
        $this->service->finalize($invoice, SaleChannel::BackOffice, $this->user->id);

        $stockAfterFirstFinalize = (float) $this->variant->fresh()->quantity;
        $cashShiftService->closeShift($shift, $this->user->id, 130.00);

        // Re-calling finalize after shift close while back_office_require_open_shift=true must be a no-op
        $this->service->finalize($invoice, SaleChannel::BackOffice, $this->user->id);

        $invoice->refresh();
        $this->assertSame($shift->id, $invoice->cash_shift_id);
        $this->assertSame($stockAfterFirstFinalize, (float) $this->variant->fresh()->quantity);
    }

    public function test_company_admin_multi_store_and_cross_user_back_office_sale_finalization(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $company = Company::findOrFail($this->user->company_id);
        app(CreateDefaultCompanyRolesAction::class)->execute($company);
        setPermissionsTeamId($company->id);

        $storeB = Store::factory()->create([
            'company_id' => $company->id,
            'back_office_require_open_shift' => true,
        ]);
        $this->store->update(['back_office_require_open_shift' => true]);

        $productB = Product::factory()->create([
            'company_id' => $company->id,
            'store_id' => $storeB->id,
            'category_id' => ProductCategory::factory()->create(['company_id' => $company->id, 'store_id' => $storeB->id])->id,
            'tax_class_id' => TaxClass::where('company_id', $company->id)->value('id'),
        ]);
        $variantB = ProductVariant::factory()->withStock(30)->create([
            'company_id' => $company->id,
            'store_id' => $storeB->id,
            'product_id' => $productB->id,
            'uom_id' => UnitOfMeasure::factory()->create(['company_id' => $company->id, 'store_id' => $storeB->id])->id,
            'retail_price' => 50.00,
        ]);

        auth()->forgetGuards();
        $admin = User::factory()->create(['company_id' => $company->id, 'store_id' => null, 'is_active' => true]);
        $admin->assignRole(Roles::COMPANY_ADMIN->value);

        $cashier = User::factory()->create(['company_id' => $company->id, 'store_id' => $this->store->id, 'is_active' => true]);
        $cashier->assignRole(Roles::CASHIER->value);

        $cashShiftService = CashShiftService::make();

        // Cashier opens shift and creates draft in Store A; Admin opens their own shift in Store A
        $this->actingAs($cashier);
        $cashierShift = $cashShiftService->openShift($this->store->id, $cashier->id, 200.00);
        $cashierDraft = $this->createDraftSaleInvoice($this->store, $this->variant, 2.0, 25.0, PaymentMethod::Cash, $cashier);

        $this->actingAs($admin);
        $adminShiftA = $cashShiftService->openShift($this->store->id, $admin->id, 300.00);

        // Admin finalizes Cashier's draft -> attaches ADMIN's shift (never Cashier's shift)
        $this->service->finalize($cashierDraft, SaleChannel::BackOffice, $admin->id);
        $this->assertSame($adminShiftA->id, $cashierDraft->fresh()->cash_shift_id);
        $this->assertSame(0.0, $cashShiftService->getShiftBreakdown($cashierShift)['cash_sales']);
        $this->assertSame(50.0, $cashShiftService->getShiftBreakdown($adminShiftA)['cash_sales']);

        // Store B (back_office_require_open_shift = true) blocks Admin because Store A shift is never reused
        $storeBDraft = $this->createDraftSaleInvoice($storeB, $variantB, 1.0, 50.0, PaymentMethod::Cash, $admin);
        try {
            $this->service->finalize($storeBDraft, SaleChannel::BackOffice, $admin->id);
            $this->fail('Expected Store B back-office finalize to be blocked without Store B shift.');
        } catch (CashShiftException $e) {
            $this->assertSame(__('cash_shift.back_office_open_shift_required'), $e->getMessage());
        }

        // Disable Store B requirement -> succeeds unlinked
        $storeB->update(['back_office_require_open_shift' => false]);
        $this->service->finalize($storeBDraft, SaleChannel::BackOffice, $admin->id);
        $this->assertSame(SaleInvoiceStatus::Finalized, $storeBDraft->fresh()->status);
        $this->assertNull($storeBDraft->fresh()->cash_shift_id);
    }

    public function test_recalculate_totals_and_finalize_throw_when_wholesale_is_disabled(): void
    {
        $disabledVariant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->variant->company_id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'uom_id' => $this->variant->uom_id,
            'retail_price' => 30.00,
            'wholesale_enabled' => false,
            'wholesale_price' => null,
            'wholesale_qty_threshold' => 0,
        ]);

        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->store->company_id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
            'payment_method' => PaymentMethod::Cash,
            'created_by' => $this->user->id,
        ]);

        SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $disabledVariant->id,
            'quantity' => 3.000,
            'unit_price' => 0.0000,
            'price_type' => PriceType::Wholesale,
            'subtotal' => 0.00,
            'line_total' => 0.00,
        ]);

        // 1. recalculateTotals() blocks wholesale when wholesale_enabled = false
        try {
            $this->service->recalculateTotals($invoice);
            $this->fail('Expected SaleInvoiceException in recalculateTotals() when wholesale_enabled is false.');
        } catch (SaleInvoiceException $e) {
            $this->assertSame(
                __('sale_invoice.wholesale_not_enabled', ['item' => $disabledVariant->full_qualified_name]),
                $e->getMessage()
            );
        }

        // 2. Direct finalize() on a stale draft also blocks wholesale when wholesale_enabled = false
        try {
            $this->service->finalize($invoice, SaleChannel::BackOffice, $this->user->id);
            $this->fail('Expected SaleInvoiceException in finalize() when wholesale_enabled is false.');
        } catch (SaleInvoiceException $e) {
            $this->assertSame(
                __('sale_invoice.wholesale_not_enabled', ['item' => $disabledVariant->full_qualified_name]),
                $e->getMessage()
            );
        }

        $this->assertSame(SaleInvoiceStatus::Draft, $invoice->fresh()->status);
        $this->assertSame(20.0, (float) $disabledVariant->fresh()->quantity);
    }

    public function test_recalculate_totals_throws_variant_wrong_store_for_store_and_company_users(): void
    {
        $otherStore = Store::factory()->create(['company_id' => $this->store->company_id]);
        $companyAdmin = User::factory()->create([
            'company_id' => $this->store->company_id,
            'store_id' => null,
            'is_active' => true,
        ]);

        Auth::logout();
        $otherProduct = Product::factory()->create([
            'company_id' => $this->store->company_id,
            'store_id' => $otherStore->id,
        ]);
        $otherVariant = ProductVariant::factory()->withStock(50)->create([
            'company_id' => $this->store->company_id,
            'store_id' => $otherStore->id,
            'product_id' => $otherProduct->id,
        ]);

        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->store->company_id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
            'payment_method' => PaymentMethod::Cash,
            'created_by' => $this->user->id,
        ]);

        SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $otherVariant->id,
            'quantity' => 2.000,
            'unit_price' => 15.0000,
            'price_type' => PriceType::Wholesale,
            'subtotal' => 30.00,
            'line_total' => 30.00,
        ]);

        // 1. Store-level user: BelongsToStore filters $item->variant to null
        $this->actingAs($this->user);
        try {
            $this->service->recalculateTotals($invoice);
            $this->fail('Expected SaleInvoiceException::variantWrongStore for store-level user.');
        } catch (SaleInvoiceException $e) {
            $this->assertSame(__('sale_invoice.product_wrong_store'), $e->getMessage());
            $this->assertSame(['variant_id' => $otherVariant->id, 'store_id' => $this->store->id], $e->context());
        }

        // 2. Company-level user: $variant->product->store_id !== $invoice->store_id
        $this->actingAs($companyAdmin);
        try {
            $this->service->recalculateTotals($invoice);
            $this->fail('Expected SaleInvoiceException::variantWrongStore for company-level user.');
        } catch (SaleInvoiceException $e) {
            $this->assertSame(__('sale_invoice.product_wrong_store'), $e->getMessage());
            $this->assertSame(['variant_id' => $otherVariant->id, 'store_id' => $this->store->id], $e->context());
        }
    }

    public function test_finalize_return_throws_variant_wrong_store_for_store_and_company_users_without_null_crash(): void
    {
        $this->store->update(['back_office_require_open_shift' => false]);

        $otherStore = Store::factory()->create(['company_id' => $this->store->company_id]);
        $companyAdmin = User::factory()->create([
            'company_id' => $this->store->company_id,
            'store_id' => null,
            'is_active' => true,
        ]);

        Auth::logout();
        $otherProduct = Product::factory()->create([
            'company_id' => $this->store->company_id,
            'store_id' => $otherStore->id,
        ]);
        $otherVariant = ProductVariant::factory()->withStock(40)->create([
            'company_id' => $this->store->company_id,
            'store_id' => $otherStore->id,
            'product_id' => $otherProduct->id,
        ]);

        $originalInvoice = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->store->company_id,
            'store_id' => $this->store->id,
            'payment_method' => PaymentMethod::Cash,
            'created_by' => $this->user->id,
            'finalized_by' => $this->user->id,
        ]);

        $originalItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $originalInvoice->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 5.000,
            'unit_price' => 15.0000,
            'subtotal' => 75.00,
            'line_total' => 75.00,
        ]);

        $return = SaleReturnInvoice::factory()->create([
            'company_id' => $this->store->company_id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $originalInvoice->id,
            'status' => SaleReturnStatus::Draft,
            'refund_method' => PaymentMethod::Cash,
            'refund_cash_source' => CashSource::StoreSafe,
            'created_by' => $this->user->id,
        ]);

        SaleReturnInvoiceItem::factory()->create([
            'sale_return_invoice_id' => $return->id,
            'product_variant_id' => $otherVariant->id,
            'original_item_id' => $originalItem->id,
            'quantity' => 2.000,
            'unit_price' => 15.0000,
            'effective_unit_refund' => 15.0000,
            'item_refund_total' => 30.00,
        ]);

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);

            // Store-level user (BelongsToStore filters Store B variant to null)
            $this->actingAs($this->user);
            try {
                $this->service->finalizeReturn($return, $this->user->id);
                $this->fail("Expected SaleReturnException::variantWrongStore for store-level user in [{$locale}].");
            } catch (SaleReturnException $e) {
                $this->assertSame(__('sale_return.finalize_failed'), $e->getTitle());
                $this->assertSame(__('sale_return.product_wrong_store'), $e->getMessage());
                $this->assertSame(['variant_id' => $otherVariant->id, 'store_id' => $this->store->id], $e->context());
            }

            // Company-level user ($variant->product->store_id !== $return->store_id)
            $this->actingAs($companyAdmin);
            try {
                $this->service->finalizeReturn($return, $companyAdmin->id);
                $this->fail("Expected SaleReturnException::variantWrongStore for company-level user in [{$locale}].");
            } catch (SaleReturnException $e) {
                $this->assertSame(__('sale_return.finalize_failed'), $e->getTitle());
                $this->assertSame(__('sale_return.product_wrong_store'), $e->getMessage());
                $this->assertSame(['variant_id' => $otherVariant->id, 'store_id' => $this->store->id], $e->context());
            }
        }

        $this->assertSame(SaleReturnStatus::Draft, $return->fresh()->status);
        $this->assertSame(40.0, (float) $otherVariant->fresh()->quantity);
        $this->assertSame(0, InventoryMovement::query()->where('reference_id', $return->id)->where('reference_type', SaleReturnInvoice::class)->count());
    }
}
