<?php

namespace Tests\Feature;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\DTOs\Checkout\CartItemDTO;
use App\DTOs\Checkout\CheckoutMetaDataDTO;
use App\Enums\CashMovementType;
use App\Enums\CashShiftStatus;
use App\Enums\CashSource;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\Roles;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SaleReturnStatus;
use App\Exceptions\CashShiftException;
use App\Exceptions\DeletionException;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\SaleReturnInvoice;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Services\CashShiftService;
use App\Services\PosCheckoutService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CashShiftServiceTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Store $store;

    protected User $cashierA;

    protected User $cashierB;

    protected User $manager;

    protected ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        setPermissionsTeamId($this->company->id);

        $this->store = Store::factory()->create([
            'company_id' => $this->company->id,
            'pos_require_open_shift' => false,
        ]);

        $this->cashierA = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->cashierA->assignRole(Roles::CASHIER->value);

        $this->cashierB = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->cashierB->assignRole(Roles::CASHIER->value);

        $this->manager = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->manager->assignRole(Roles::STORE_MANAGER->value);

        $taxClass = TaxClass::factory()->create([
            'company_id' => $this->company->id,
            'rate' => 0,
        ]);
        $category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'category_id' => $category->id,
            'tax_class_id' => $taxClass->id,
        ]);
        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $this->variant = ProductVariant::factory()->withStock(100)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 100.00,
            'wholesale_enabled' => false,
        ]);
    }

    private function checkoutCart(User $user, PaymentMethod $method, float $qty = 1.0, ?int $draftId = null): SaleInvoice
    {
        $this->actingAs($user);

        return PosCheckoutService::make()->checkout(
            [
                CartItemDTO::fromArray([
                    'variant_id' => $this->variant->id,
                    'qty' => $qty,
                    'price_type' => PriceType::Retail->value,
                ]),
            ],
            CheckoutMetaDataDTO::fromArray([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'payment_method' => $method->value,
                'draft_invoice_id' => $draftId,
            ]),
            $user->id
        );
    }

    public function test_open_shift_supports_zero_and_positive_float_and_enforces_unique_open_lock(): void
    {
        $service = CashShiftService::make();

        $this->actingAs($this->cashierA);
        $zeroFloatShift = $service->openShift($this->store->id, $this->cashierA->id, 0.00, 'Morning start');

        $this->assertSame(CashShiftStatus::Open, $zeroFloatShift->status);
        $this->assertSame(1, $zeroFloatShift->open_lock);
        $this->assertSame('0.00', $zeroFloatShift->opening_float);
        $this->assertSame('Morning start', $zeroFloatShift->notes);

        // Concurrent second cashier in same store succeeds cleanly
        $this->actingAs($this->cashierB);
        $secondCashierShift = $service->openShift($this->store->id, $this->cashierB->id, 250.55);
        $this->assertSame(CashShiftStatus::Open, $secondCashierShift->status);
        $this->assertSame(1, $secondCashierShift->open_lock);

        // Same user opening a duplicate shift in same store throws CashShiftException
        $this->actingAs($this->cashierA);
        $this->expectException(CashShiftException::class);
        $service->openShift($this->store->id, $this->cashierA->id, 100.00);
    }

    public function test_negative_opening_float_is_rejected_and_closing_releases_open_lock_for_reopening(): void
    {
        $this->actingAs($this->cashierA);
        $service = CashShiftService::make();

        try {
            $service->openShift($this->store->id, $this->cashierA->id, -10.00);
            $this->fail('Expected CashShiftException for negative opening float.');
        } catch (CashShiftException $e) {
            $this->assertSame(__('cash_shift.invalid_amount'), $e->getMessage());
        }

        $shift1 = $service->openShift($this->store->id, $this->cashierA->id, 300.00);
        $closed = $service->closeShift($shift1, $this->cashierA->id, 300.00, 'Clean close');

        $this->assertSame(CashShiftStatus::Closed, $closed->status);
        $this->assertNull($closed->open_lock);
        $this->assertNotNull($closed->closed_at);

        // Reopening a second shift after closing succeeds cleanly
        $shift2 = $service->openShift($this->store->id, $this->cashierA->id, 500.00);
        $this->assertSame(CashShiftStatus::Open, $shift2->status);
        $this->assertSame(1, $shift2->open_lock);
    }

    public function test_movements_validation_and_shift_breakdown_across_all_channels_and_movement_types(): void
    {
        $this->actingAs($this->cashierA);
        $service = CashShiftService::make();
        $shift = $service->openShift($this->store->id, $this->cashierA->id, 1000.15, 'Opening note');

        // Sales across all 4 channels
        $this->checkoutCart($this->cashierA, PaymentMethod::Cash, 2.0);          // 200.00 Cash
        $this->checkoutCart($this->cashierA, PaymentMethod::Cash, 1.0);          // 100.00 Cash -> Total Cash Sales: 300.00
        $this->checkoutCart($this->cashierA, PaymentMethod::Card, 1.0);          // 100.00 Card
        $this->checkoutCart($this->cashierA, PaymentMethod::MobileWallet, 2.0);  // 200.00 Mobile Wallet
        $this->checkoutCart($this->cashierA, PaymentMethod::Instapay, 1.0);      // 100.00 InstaPay

        // Movements across all 4 types
        $service->recordMovement($shift, $this->cashierA->id, CashMovementType::CashIn, 150.25, 'Coins top-up');
        $service->recordMovement($shift, $this->cashierA->id, CashMovementType::CashDrop, 200.00, 'Safe drop');
        $service->recordMovement($shift, $this->cashierA->id, CashMovementType::PettyCashOut, 45.10, 'Delivery fee');
        $service->recordMovement($shift, $this->cashierA->id, CashMovementType::CashRefund, 50.05, 'Manual refund #99');

        // Zero and negative movement amounts must fail
        foreach ([0.0, -25.0] as $badAmount) {
            try {
                $service->recordMovement($shift, $this->cashierA->id, CashMovementType::CashIn, $badAmount, 'Invalid');
                $this->fail('Expected CashShiftException for non-positive movement amount.');
            } catch (CashShiftException $e) {
                $this->assertSame(__('cash_shift.invalid_amount'), $e->getMessage());
            }
        }

        $breakdown = $service->getShiftBreakdown($shift);

        $this->assertSame(1000.15, $breakdown['opening_float']);
        $this->assertSame(300.00, $breakdown['cash_sales']);
        $this->assertSame(100.00, $breakdown['card_sales']);
        $this->assertSame(200.00, $breakdown['mobile_wallet_sales']);
        $this->assertSame(100.00, $breakdown['instapay_sales']);
        $this->assertSame(700.00, $breakdown['total_sales']);
        $this->assertSame(5, $breakdown['invoices_count']);

        $this->assertSame(150.25, $breakdown['cash_in']);
        $this->assertSame(200.00, $breakdown['cash_drop']);
        $this->assertSame(45.10, $breakdown['petty_cash_out']);
        $this->assertSame(50.05, $breakdown['cash_refund']);
        $this->assertSame(295.15, $breakdown['total_cash_out']);
        $this->assertSame(-144.90, $breakdown['net_cash_movements']);
        $this->assertSame(4, $breakdown['movements_count']);

        // N8 regression guard: zero returns leave expected_cash unchanged and all return keys at zero
        $this->assertSame(0.0, $breakdown['cash_refund_drawer']);
        $this->assertSame(0.0, $breakdown['cash_refund_store_safe']);
        $this->assertSame(0.0, $breakdown['card_refunds']);
        $this->assertSame(0.0, $breakdown['mobile_wallet_refunds']);
        $this->assertSame(0.0, $breakdown['instapay_refunds']);
        $this->assertSame(0.0, $breakdown['total_refunds']);
        $this->assertSame(0, $breakdown['returns_count']);

        // 1000.15 + 300.00 + 150.25 - (200.00 + 45.10 + 50.05) = 1155.25
        $this->assertSame(1155.25, $breakdown['expected_cash']);

        // Close with short variance (-15.25)
        $closed = $service->closeShift($shift, $this->manager->id, 1140.00, 'Counted with manager');

        $this->assertSame(CashShiftStatus::Closed, $closed->status);
        $this->assertSame($this->manager->id, $closed->closed_by);
        $this->assertSame('1155.25', $closed->expected_cash);
        $this->assertSame('1140.00', $closed->actual_cash);
        $this->assertSame('-15.25', $closed->variance);
        $this->assertSame("Opening note\n---\nCounted with manager", $closed->notes);

        // Double close rejected (idempotent)
        try {
            $service->closeShift($closed, $this->manager->id, 1140.00);
            $this->fail('Expected CashShiftException on double close.');
        } catch (CashShiftException $e) {
            $this->assertSame(__('cash_shift.shift_already_closed'), $e->getMessage());
        }

        // Movement on closed shift rejected
        $this->expectException(CashShiftException::class);
        $service->recordMovement($closed, $this->cashierA->id, CashMovementType::CashIn, 10.00, 'Late add');
    }

    public function test_close_shift_handles_balanced_zero_cash_and_overage_variances(): void
    {
        $this->actingAs($this->cashierA);
        $service = CashShiftService::make();

        $shiftZero = $service->openShift($this->store->id, $this->cashierA->id, 0.00);
        $closedZero = $service->closeShift($shiftZero, $this->cashierA->id, 0.00);
        $this->assertSame('0.00', $closedZero->variance);
        $this->assertSame('0.00', $closedZero->actual_cash);

        $shiftOver = $service->openShift($this->store->id, $this->cashierA->id, 100.00);
        $closedOver = $service->closeShift($shiftOver, $this->cashierA->id, 125.75);
        $this->assertSame('100.00', $closedOver->expected_cash);
        $this->assertSame('125.75', $closedOver->actual_cash);
        $this->assertSame('25.75', $closedOver->variance);
    }

    public function test_held_drafts_remain_unlinked_and_resumed_draft_credits_finalizing_shift(): void
    {
        $this->actingAs($this->cashierA);
        $service = CashShiftService::make();
        $shift1 = $service->openShift($this->store->id, $this->cashierA->id, 200.00);

        $heldDraft = PosCheckoutService::make()->holdCart(
            [
                CartItemDTO::fromArray([
                    'variant_id' => $this->variant->id,
                    'qty' => 2.0,
                    'price_type' => PriceType::Retail->value,
                ]),
            ],
            CheckoutMetaDataDTO::fromArray([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'payment_method' => PaymentMethod::Cash->value,
                'hold_reference' => 'Table 5',
            ]),
            $this->cashierA->id
        );

        // Draft must NOT attach cash_shift_id or affect Shift 1 expected cash
        $this->assertNull($heldDraft->cash_shift_id);
        $this->assertSame(0.0, $service->getShiftBreakdown($shift1)['cash_sales']);
        $closedShift1 = $service->closeShift($shift1, $this->cashierA->id, 200.00);
        $this->assertSame('200.00', $closedShift1->expected_cash);
        $this->assertSame('0.00', $closedShift1->variance);

        // Cashier B opens Shift 2, resumes the draft held during Shift 1, and finalizes it
        $this->actingAs($this->cashierB);
        $shift2 = $service->openShift($this->store->id, $this->cashierB->id, 100.00);
        $finalized = $this->checkoutCart($this->cashierB, PaymentMethod::Cash, 2.0, $heldDraft->id);

        $this->assertSame($shift2->id, $finalized->cash_shift_id);
        $this->assertSame(200.00, $service->getShiftBreakdown($shift2)['cash_sales']);
        $this->assertSame(300.00, $service->getShiftBreakdown($shift2)['expected_cash']);
        $this->assertSame(0.0, $service->getShiftBreakdown($closedShift1)['cash_sales']);
    }

    public function test_checkout_enforces_require_open_shift_store_setting(): void
    {
        // When require_open_shift is false and no shift is open, checkout succeeds with null cash_shift_id
        $invoiceWithoutShift = $this->checkoutCart($this->cashierA, PaymentMethod::Cash, 1.0);
        $this->assertNull($invoiceWithoutShift->cash_shift_id);

        // Enable pos_require_open_shift on store
        $this->store->update(['pos_require_open_shift' => true]);

        try {
            $this->checkoutCart($this->cashierA, PaymentMethod::Cash, 1.0);
            $this->fail('Expected CashShiftException when require_open_shift is true and no shift is open.');
        } catch (CashShiftException $e) {
            $this->assertSame(__('cash_shift.open_shift_required'), $e->getMessage());
        }

        // Open shift -> checkout succeeds and links cash_shift_id
        $this->actingAs($this->cashierA);
        $shift = CashShiftService::make()->openShift($this->store->id, $this->cashierA->id, 100.00);
        $invoiceWithShift = $this->checkoutCart($this->cashierA, PaymentMethod::Cash, 1.0);

        $this->assertSame($shift->id, $invoiceWithShift->cash_shift_id);
    }

    public function test_company_admin_keeps_shifts_and_checkouts_isolated_per_selected_store(): void
    {
        $admin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $admin->assignRole(Roles::COMPANY_ADMIN->value);

        $storeB = Store::factory()->create([
            'company_id' => $this->company->id,
            'pos_require_open_shift' => true,
        ]);

        $categoryB = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
        ]);
        $productB = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
            'category_id' => $categoryB->id,
            'tax_class_id' => TaxClass::where('company_id', $this->company->id)->value('id'),
        ]);
        $uomB = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
        ]);
        $variantB = ProductVariant::factory()->withStock(50)->create([
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
            'product_id' => $productB->id,
            'uom_id' => $uomB->id,
            'retail_price' => 75.00,
            'wholesale_enabled' => false,
        ]);

        $this->actingAs($admin);
        $service = CashShiftService::make();

        // Admin opens shift in Store A
        $shiftA = $service->openShift($this->store->id, $admin->id, 200.00);

        // Switching to Store B (require_open_shift = true) must NOT reuse Store A's open shift
        try {
            PosCheckoutService::make()->checkout(
                [
                    CartItemDTO::fromArray([
                        'variant_id' => $variantB->id,
                        'qty' => 1,
                        'price_type' => PriceType::Retail->value,
                    ]),
                ],
                CheckoutMetaDataDTO::fromArray([
                    'company_id' => $this->company->id,
                    'store_id' => $storeB->id,
                    'payment_method' => PaymentMethod::Cash->value,
                ]),
                $admin->id
            );
            $this->fail('Expected CashShiftException because Store B has no open shift for admin.');
        } catch (CashShiftException $e) {
            $this->assertSame(__('cash_shift.open_shift_required'), $e->getMessage());
        }

        // Admin opens separate shift in Store B -> checkout links cleanly to Store B's shift
        $shiftB = $service->openShift($storeB->id, $admin->id, 300.00);
        $this->assertNotSame($shiftA->id, $shiftB->id);
        $this->assertSame($storeB->id, $shiftB->store_id);

        $invoiceB = PosCheckoutService::make()->checkout(
            [
                CartItemDTO::fromArray([
                    'variant_id' => $variantB->id,
                    'qty' => 2,
                    'price_type' => PriceType::Retail->value,
                ]),
            ],
            CheckoutMetaDataDTO::fromArray([
                'company_id' => $this->company->id,
                'store_id' => $storeB->id,
                'payment_method' => PaymentMethod::Cash->value,
            ]),
            $admin->id
        );

        $this->assertSame($shiftB->id, $invoiceB->cash_shift_id);
        $this->assertSame(0.0, $service->getShiftBreakdown($shiftA)['cash_sales']);
        $this->assertSame(150.0, $service->getShiftBreakdown($shiftB)['cash_sales']);

        $closedShiftA = $service->closeShift($shiftA, $admin->id, 200.00);
        $this->assertSame(CashShiftStatus::Closed, $closedShiftA->status);
        $this->assertTrue($shiftB->fresh()->isOpen());
    }

    public function test_store_level_user_cannot_mutate_another_stores_shift(): void
    {
        $storeB = Store::factory()->create(['company_id' => $this->company->id]);
        $cashierStoreB = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
            'is_active' => true,
        ]);
        $cashierStoreB->assignRole(Roles::CASHIER->value);

        $this->actingAs($cashierStoreB);
        $shiftB = CashShiftService::make()->openShift($storeB->id, $cashierStoreB->id, 100.00);

        // Manager from Store A must be blocked by BelongsToStore global scope
        $this->actingAs($this->manager);

        try {
            CashShiftService::make()->recordMovement($shiftB, $this->manager->id, CashMovementType::CashIn, 50.00, 'Cross-store attempt');
            $this->fail('Expected ModelNotFoundException when Store A user modifies Store B shift.');
        } catch (ModelNotFoundException) {
            // Expected global-scope isolation
        }

        try {
            CashShiftService::make()->closeShift($shiftB, $this->manager->id, 100.00);
            $this->fail('Expected ModelNotFoundException when Store A user closes Store B shift.');
        } catch (ModelNotFoundException) {
            // Expected global-scope isolation
        }

        $this->assertTrue($shiftB->fresh()->isOpen());
    }

    public function test_open_shift_translates_concurrent_unique_constraint_violation_into_cash_shift_exception(): void
    {
        $this->actingAs($this->cashierA);
        $simulatedRaceFired = false;

        // Simulate a concurrent request winning the insert right after exists() returned false
        CashShift::creating(function (CashShift $shift) use (&$simulatedRaceFired): void {
            if ($simulatedRaceFired) {
                return;
            }

            $simulatedRaceFired = true;

            DB::table('cash_shifts')->insert([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'user_id' => $this->cashierA->id,
                'status' => CashShiftStatus::Open->value,
                'open_lock' => 1,
                'opening_float' => 100.00,
                'opened_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        try {
            CashShiftService::make()->openShift($this->store->id, $this->cashierA->id, 200.00);
            $this->fail('Expected CashShiftException::alreadyHasOpenShift() when unique open_lock constraint fires.');
        } catch (CashShiftException $e) {
            $this->assertSame(__('cash_shift.already_has_open_shift'), $e->getMessage());
        } finally {
            CashShift::flushEventListeners();
            CashShift::boot();
        }
    }

    public function test_record_movement_rejects_sub_cent_amounts_that_round_to_zero(): void
    {
        $this->actingAs($this->cashierA);
        $service = CashShiftService::make();
        $shift = $service->openShift($this->store->id, $this->cashierA->id, 100.00);

        foreach ([0.004, 0.001, 0.0049] as $subCentAmount) {
            try {
                $service->recordMovement($shift, $this->cashierA->id, CashMovementType::CashIn, $subCentAmount, 'Tiny amount');
                $this->fail("Expected CashShiftException for sub-cent amount [{$subCentAmount}].");
            } catch (CashShiftException $e) {
                $this->assertSame(__('cash_shift.invalid_amount'), $e->getMessage());
            }
        }

        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_close_shift_rejects_negative_actual_cash_and_handles_negative_expected_cash_and_rounding(): void
    {
        $this->actingAs($this->cashierA);
        $service = CashShiftService::make();

        // 1. Negative actual cash is rejected
        $shift = $service->openShift($this->store->id, $this->cashierA->id, 100.00);

        try {
            $service->closeShift($shift, $this->cashierA->id, -0.01);
            $this->fail('Expected CashShiftException for negative actual_cash.');
        } catch (CashShiftException $e) {
            $this->assertSame(__('cash_shift.invalid_amount'), $e->getMessage());
        }

        // 2. Negative expected cash (outflows exceed opening float + cash sales) is NOT clamped to 0
        $service->recordMovement($shift, $this->cashierA->id, CashMovementType::CashRefund, 150.00, 'Large cash refund');
        $closedNegativeExpected = $service->closeShift($shift, $this->cashierA->id, 0.00);

        $this->assertSame('-50.00', $closedNegativeExpected->expected_cash);
        $this->assertSame('0.00', $closedNegativeExpected->actual_cash);
        $this->assertSame('50.00', $closedNegativeExpected->variance);

        // 3. Multi-decimal rounding precision (100.11 - 33.34 = 66.77, actual 66.77 -> 0.00 variance)
        $precisionShift = $service->openShift($this->store->id, $this->cashierA->id, 100.105);
        $service->recordMovement($precisionShift, $this->cashierA->id, CashMovementType::PettyCashOut, 33.335, 'Rounding check');
        $closedPrecision = $service->closeShift($precisionShift, $this->cashierA->id, 66.774);

        $this->assertSame('100.11', $closedPrecision->opening_float);
        $this->assertSame('66.77', $closedPrecision->expected_cash);
        $this->assertSame('66.77', $closedPrecision->actual_cash);
        $this->assertSame('0.00', $closedPrecision->variance);
    }

    public function test_get_shift_breakdown_fails_loudly_on_unrecognized_payment_method(): void
    {
        $this->actingAs($this->cashierA);
        $service = CashShiftService::make();
        $shift = $service->openShift($this->store->id, $this->cashierA->id, 100.00);

        DB::table('sale_invoices')->insert([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'cash_shift_id' => $shift->id,
            'invoice_number' => 'SI-UNKNOWN-001',
            'status' => SaleInvoiceStatus::Finalized->value,
            'payment_method' => 'bank_transfer_future',
            'subtotal' => 250.00,
            'total_before_tax' => 250.00,
            'total_tax_amount' => 0.00,
            'total_amount' => 250.00,
            'created_by' => $this->cashierA->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unrecognized payment_method [bank_transfer_future]');

        $service->getShiftBreakdown($shift);
    }

    public function test_get_shift_breakdown_fails_loudly_on_unrecognized_cash_movement_type(): void
    {
        $this->actingAs($this->cashierA);
        $service = CashShiftService::make();
        $shift = $service->openShift($this->store->id, $this->cashierA->id, 100.00);

        DB::table('cash_movements')->insert([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'cash_shift_id' => $shift->id,
            'user_id' => $this->cashierA->id,
            'type' => 'future_adjustment_type',
            'amount' => 25.00,
            'reason' => 'Legacy movement',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unrecognized cash_movement type [future_adjustment_type]');

        $service->getShiftBreakdown($shift);
    }

    public function test_get_shift_breakdown_reconciles_all_sales_movements_and_return_refund_channels_and_ignores_noise(): void
    {
        $this->actingAs($this->cashierA);
        $service = CashShiftService::make();
        $shift = $service->openShift($this->store->id, $this->cashierA->id, 1000.00, 'Full reconciliation');

        $otherShift = $service->openShift($this->store->id, $this->cashierB->id, 500.00);

        // Sales across all 4 channels
        $cashInvoice = $this->checkoutCart($this->cashierA, PaymentMethod::Cash, 3.0);           // 300.00
        $this->checkoutCart($this->cashierA, PaymentMethod::Card, 2.0);                           // 200.00
        $this->checkoutCart($this->cashierA, PaymentMethod::MobileWallet, 1.0);                   // 100.00
        $this->checkoutCart($this->cashierA, PaymentMethod::Instapay, 1.0);                       // 100.00

        // Movements across all 4 types
        $service->recordMovement($shift, $this->cashierA->id, CashMovementType::CashIn, 120.00, 'Coins');
        $service->recordMovement($shift, $this->cashierA->id, CashMovementType::CashDrop, 200.00, 'Drop');
        $service->recordMovement($shift, $this->cashierA->id, CashMovementType::PettyCashOut, 30.25, 'Tea');
        $service->recordMovement($shift, $this->cashierA->id, CashMovementType::CashRefund, 20.00, 'Manual refund');

        // Finalized returns across every refund method & cash source
        $createReturn = function (CashShift $targetShift, SaleReturnStatus $status, ?PaymentMethod $method, ?CashSource $source, float $amount) use ($cashInvoice): void {
            SaleReturnInvoice::factory()->create([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'cash_shift_id' => $targetShift->id,
                'original_invoice_id' => $cashInvoice->id,
                'status' => $status,
                'refund_method' => $method,
                'refund_cash_source' => $source,
                'total_refund_amount' => $amount,
                'finalized_at' => $status === SaleReturnStatus::Finalized ? now() : null,
                'finalized_by' => $status === SaleReturnStatus::Finalized ? $this->cashierA->id : null,
                'created_by' => $this->cashierA->id,
            ]);
        };

        $createReturn($shift, SaleReturnStatus::Finalized, PaymentMethod::Cash, CashSource::Drawer, 80.50);
        $createReturn($shift, SaleReturnStatus::Finalized, PaymentMethod::Cash, CashSource::StoreSafe, 150.00);
        $createReturn($shift, SaleReturnStatus::Finalized, PaymentMethod::Card, null, 60.00);
        $createReturn($shift, SaleReturnStatus::Finalized, PaymentMethod::MobileWallet, null, 40.00);
        $createReturn($shift, SaleReturnStatus::Finalized, PaymentMethod::Instapay, null, 25.00);

        // Noise rows: draft return on same shift + finalized return on another shift
        $createReturn($shift, SaleReturnStatus::Draft, PaymentMethod::Cash, CashSource::Drawer, 999.00);
        $createReturn($otherShift, SaleReturnStatus::Finalized, PaymentMethod::Cash, CashSource::Drawer, 888.00);

        $breakdown = $service->getShiftBreakdown($shift);

        $this->assertSame(80.50, $breakdown['cash_refund_drawer']);
        $this->assertSame(150.00, $breakdown['cash_refund_store_safe']);
        $this->assertSame(60.00, $breakdown['card_refunds']);
        $this->assertSame(40.00, $breakdown['mobile_wallet_refunds']);
        $this->assertSame(25.00, $breakdown['instapay_refunds']);
        $this->assertSame(355.50, $breakdown['total_refunds']);
        $this->assertSame(5, $breakdown['returns_count']);

        // Expected: 1000.00 + 300.00 + 120.00 - (200.00 + 30.25 + 20.00) - 80.50 = 1089.25
        $this->assertSame(1089.25, $breakdown['expected_cash']);

        $closed = $service->closeShift($shift, $this->manager->id, 1080.00);
        $this->assertSame('1089.25', $closed->expected_cash);
        $this->assertSame('-9.25', $closed->variance);
    }

    public function test_get_shift_breakdown_fails_loudly_on_unrecognized_return_refund_method(): void
    {
        $this->actingAs($this->cashierA);
        $service = CashShiftService::make();
        $shift = $service->openShift($this->store->id, $this->cashierA->id, 200.00);
        $invoice = $this->checkoutCart($this->cashierA, PaymentMethod::Cash, 1.0);

        DB::table('sale_return_invoices')->insert([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'cash_shift_id' => $shift->id,
            'original_invoice_id' => $invoice->id,
            'return_number' => 'SR-UNKNOWN-METHOD',
            'status' => SaleReturnStatus::Finalized->value,
            'refund_method' => 'crypto_future',
            'refund_cash_source' => null,
            'return_reason' => 'Test',
            'items_refund_total' => 50.00,
            'extra_items_total' => 0.00,
            'total_refund_amount' => 50.00,
            'returned_at' => now()->toDateString(),
            'finalized_at' => now(),
            'finalized_by' => $this->cashierA->id,
            'created_by' => $this->cashierA->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unrecognized or missing refund_method [crypto_future]');

        $service->getShiftBreakdown($shift);
    }

    public function test_get_shift_breakdown_fails_loudly_on_unrecognized_or_missing_return_cash_source(): void
    {
        $this->actingAs($this->cashierA);
        $service = CashShiftService::make();
        $shift = $service->openShift($this->store->id, $this->cashierA->id, 200.00);
        $invoice = $this->checkoutCart($this->cashierA, PaymentMethod::Cash, 1.0);

        DB::table('sale_return_invoices')->insert([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'cash_shift_id' => $shift->id,
            'original_invoice_id' => $invoice->id,
            'return_number' => 'SR-UNKNOWN-SOURCE',
            'status' => SaleReturnStatus::Finalized->value,
            'refund_method' => PaymentMethod::Cash->value,
            'refund_cash_source' => 'future_vault',
            'return_reason' => 'Test',
            'items_refund_total' => 25.00,
            'extra_items_total' => 0.00,
            'total_refund_amount' => 25.00,
            'returned_at' => now()->toDateString(),
            'finalized_at' => now(),
            'finalized_by' => $this->cashierA->id,
            'created_by' => $this->cashierA->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unrecognized or missing refund_cash_source [future_vault]');

        $service->getShiftBreakdown($shift);
    }

    public function test_cash_shift_variance_scopes_filter_correctly_and_exclude_null_variances(): void
    {
        $this->actingAs($this->manager);

        $openShift = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'user_id' => $this->cashierA->id,
            'variance' => null,
        ]);

        $shortShift = CashShift::factory()->closed(474.50, 500.00)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'user_id' => $this->cashierA->id,
        ]);

        $overShift = CashShift::factory()->closed(512.00, 500.00)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'user_id' => $this->cashierB->id,
        ]);

        $balancedShift = CashShift::factory()->closed(500.00, 500.00)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'user_id' => $this->manager->id,
        ]);

        $this->assertSame([$shortShift->id], CashShift::query()->shortVariance()->pluck('id')->all());
        $this->assertSame([$overShift->id], CashShift::query()->overVariance()->pluck('id')->all());
        $this->assertSame([$balancedShift->id], CashShift::query()->balanced()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$shortShift->id, $overShift->id], CashShift::query()->withDiscrepancy()->pluck('id')->all());

        $this->assertSame([$shortShift->id], CashShift::query()->varianceState('short')->pluck('id')->all());
        $this->assertSame([$overShift->id], CashShift::query()->varianceState('over')->pluck('id')->all());
        $this->assertSame([$balancedShift->id], CashShift::query()->varianceState('balanced')->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$shortShift->id, $overShift->id], CashShift::query()->varianceState('non_zero')->pluck('id')->all());
        $this->assertEqualsCanonicalizing(
            [$openShift->id, $shortShift->id, $overShift->id, $balancedShift->id],
            CashShift::query()->varianceState(null)->pluck('id')->all()
        );
    }

    public function test_record_movement_rejects_empty_and_whitespace_only_reason_in_english_and_arabic(): void
    {
        $this->actingAs($this->cashierA);
        $service = CashShiftService::make();
        $shift = $service->openShift($this->store->id, $this->cashierA->id, 100.00);

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);

            foreach (['', '   ', "\t\n\r "] as $blankReason) {
                try {
                    $service->recordMovement(
                        $shift,
                        $this->cashierA->id,
                        CashMovementType::CashIn,
                        25.00,
                        $blankReason
                    );
                    $this->fail("Expected CashShiftException::invalidReason() for blank reason in [{$locale}].");
                } catch (CashShiftException $e) {
                    $this->assertFalse($e->isConflict());
                    $this->assertSame(__('cash_shift.record_movement_failed'), $e->getTitle());
                    $this->assertSame(__('cash_shift.invalid_reason'), $e->getMessage());
                }
            }
        }

        $this->assertSame(0, CashMovement::query()->count());
    }

    public function test_open_shift_enforces_active_store_and_populates_company_id_without_authenticated_user(): void
    {
        $service = CashShiftService::make();

        $inactiveStore = Store::factory()->create([
            'company_id' => $this->company->id,
            'is_active' => false,
        ]);

        $otherCompany = Company::factory()->create(['is_active' => true]);
        $otherCompanyStore = Store::factory()->create([
            'company_id' => $otherCompany->id,
            'is_active' => true,
        ]);

        $this->actingAs($this->cashierA);

        // Inactive store in same company must be rejected with DeletionException before creating any shift
        try {
            $service->openShift($inactiveStore->id, $this->cashierA->id, 100.00);
            $this->fail('Expected DeletionException for inactive store.');
        } catch (DeletionException $e) {
            $this->assertSame(__('deletion.inactive_store_operation_not_allowed'), $e->getMessage());
        }

        // Cross-company store must be rejected under BelongsToCompany scope
        try {
            $service->openShift($otherCompanyStore->id, $this->cashierA->id, 100.00);
            $this->fail('Expected ModelNotFoundException for cross-company store.');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, CashShift::query()->count());

        // Headless / queue context (no authenticated user) explicitly populates company_id from $store
        auth()->logout();
        $this->assertFalse(auth()->hasUser());

        $headlessShift = $service->openShift($this->store->id, $this->cashierA->id, 150.00, 'Headless open');
        $this->assertSame($this->company->id, $headlessShift->company_id);
        $this->assertSame($this->store->id, $headlessShift->store_id);
        $this->assertSame(CashShiftStatus::Open, $headlessShift->status);
    }

    public function test_close_shift_passes_three_deadlock_retry_attempts_and_closes_cleanly_after_transient_rollback(): void
    {
        $service = CashShiftService::make();

        $this->actingAs($this->cashierA);
        $shift = $service->openShift($this->store->id, $this->cashierA->id, 100.00, 'Opening note');

        // Cash sale (100.00) so breakdown recalculates expected_cash = 200.00 on retry
        $this->checkoutCart($this->cashierA, PaymentMethod::Cash, 1.0);

        $realConnection = DB::connection();
        $attemptsExecuted = 0;

        DB::partialMock()
            ->shouldReceive('transaction')
            ->once()
            ->withArgs(fn (\Closure $callback, int $attempts): bool => $attempts === 3)
            ->andReturnUsing(function (\Closure $callback, int $attempts) use ($realConnection, &$attemptsExecuted): mixed {
                for ($attempt = 1; $attempt <= $attempts; $attempt++) {
                    $attemptsExecuted = $attempt;

                    try {
                        return $realConnection->transaction(static fn () => $callback(), 1);
                    } catch (DeadlockException $e) {
                        if ($attempt >= $attempts) {
                            throw $e;
                        }
                    }
                }

                return null;
            });

        $updatingEvent = 'eloquent.updating: '.CashShift::class;
        $dispatcher = CashShift::getEventDispatcher();

        $dispatcher->listen($updatingEvent, static function () use (&$attemptsExecuted): void {
            if ($attemptsExecuted === 1) {
                throw new DeadlockException('SQLSTATE[40001]: Deadlock found when trying to get lock', 1213);
            }
        });

        try {
            $closedShift = $service->closeShift($shift, $this->manager->id, 195.00, 'Closing note');
        } finally {
            $dispatcher->forget($updatingEvent);
        }

        $this->assertSame(2, $attemptsExecuted);
        $this->assertSame(CashShiftStatus::Closed, $closedShift->status);
        $this->assertNull($closedShift->open_lock);
        $this->assertSame(200.0, (float) $closedShift->expected_cash);
        $this->assertSame(195.0, (float) $closedShift->actual_cash);
        $this->assertSame(-5.0, (float) $closedShift->variance);
        $this->assertSame("Opening note\n---\nClosing note", $closedShift->notes);
    }

    public function test_close_shift_rethrows_when_all_deadlock_retry_attempts_are_exhausted(): void
    {
        $service = CashShiftService::make();

        $this->actingAs($this->cashierA);
        $shift = $service->openShift($this->store->id, $this->cashierA->id, 200.00, 'Still open');

        $realConnection = DB::connection();
        $attemptsExecuted = 0;

        DB::partialMock()
            ->shouldReceive('transaction')
            ->once()
            ->withArgs(fn (\Closure $callback, int $attempts): bool => $attempts === 3)
            ->andReturnUsing(function (\Closure $callback, int $attempts) use ($realConnection, &$attemptsExecuted): mixed {
                for ($attempt = 1; $attempt <= $attempts; $attempt++) {
                    $attemptsExecuted = $attempt;

                    try {
                        return $realConnection->transaction(static fn () => $callback(), 1);
                    } catch (DeadlockException $e) {
                        if ($attempt >= $attempts) {
                            throw $e;
                        }
                    }
                }

                return null;
            });

        $updatingEvent = 'eloquent.updating: '.CashShift::class;
        $dispatcher = CashShift::getEventDispatcher();

        $dispatcher->listen($updatingEvent, static function (): void {
            throw new DeadlockException('SQLSTATE[40001]: Persistent deadlock', 1213);
        });

        try {
            $service->closeShift($shift, $this->manager->id, 200.00, 'Failed close');
            $this->fail('Expected DeadlockException after 3 failed transaction attempts.');
        } catch (DeadlockException $e) {
            $this->assertStringContainsString('Persistent deadlock', $e->getMessage());
        } finally {
            $dispatcher->forget($updatingEvent);
        }

        $this->assertSame(3, $attemptsExecuted);
        $freshShift = $shift->fresh();
        $this->assertSame(CashShiftStatus::Open, $freshShift->status);
        $this->assertSame(1, $freshShift->open_lock);
        $this->assertNull($freshShift->closed_at);
        $this->assertNull($freshShift->expected_cash);
        $this->assertSame('Still open', $freshShift->notes);
    }
}
