<?php

namespace Tests\Feature;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\CashMovementType;
use App\Enums\CashShiftStatus;
use App\Enums\DiscountType;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\Roles;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SoundType;
use App\Exceptions\DraftInvoiceUnavailableException;
use App\Exceptions\SaleInvoiceException;
use App\Filament\Pages\PosTerminal;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Services\CashShiftService;
use App\Services\PosCheckoutService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PosTerminalExceptionRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $store;

    private Store $otherStore;

    private User $cashier;

    private ProductVariant $retailVariant;

    private ProductVariant $wholesaleVariant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        $this->store = Store::factory()->create([
            'company_id' => $this->company->id,
            'is_active' => true,
            'pos_require_open_shift' => false,
            'back_office_require_open_shift' => false,
        ]);
        $this->otherStore = Store::factory()->create([
            'company_id' => $this->company->id,
            'is_active' => true,
            'pos_require_open_shift' => false,
            'back_office_require_open_shift' => false,
        ]);

        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->company->id);

        $this->cashier = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->cashier->assignRole(Roles::COMPANY_ADMIN->value);

        $category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $tax = TaxClass::factory()->create(['company_id' => $this->company->id, 'rate' => 0]);
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'category_id' => $category->id,
            'tax_class_id' => $tax->id,
        ]);

        $this->retailVariant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 50.00,
            'min_retail_price' => 45.00,
            'retail_is_price_negotiable' => false,
            'wholesale_enabled' => false,
        ]);

        $this->wholesaleVariant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 40.00,
            'wholesale_enabled' => true,
            'wholesale_price' => 30.00,
            'wholesale_qty_threshold' => 5,
            'min_retail_price' => 28.00,
            'retail_is_price_negotiable' => true,
        ]);

        $this->actingAs($this->cashier);
    }

    /**
     * Assert that the latest Filament danger notification contains the given body text
     * without locking onto a specific exception title before POS title UX review completes.
     */
    private function assertLastDangerNotificationBody(string $expectedBody): void
    {
        $notifications = array_values(session()->get('filament.notifications', []));
        $this->assertNotEmpty($notifications, 'Expected at least one Filament notification in session.');
        $last = end($notifications);

        $this->assertSame('danger', $last['status'] ?? null);
        $this->assertSame($expectedBody, $last['body'] ?? null);
    }

    public function test_checkout_with_missing_open_shift_rolls_back_all_records_refreshes_shift_and_plays_error_sound(): void
    {
        $this->store->update(['pos_require_open_shift' => true]);

        Log::spy();
        Exceptions::fake();

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [
                ['variant_id' => $this->retailVariant->id, 'qty' => 2, 'price_type' => PriceType::Retail->value],
            ], [
                'payment_method' => PaymentMethod::Cash->value,
                'is_takeaway' => true,
            ])
            ->assertNotDispatched('checkout-successful')
            ->assertDispatched('play-sound', type: SoundType::Error->value)
            ->assertSet('activeShiftId', null);

        $this->assertLastDangerNotificationBody(__('cash_shift.open_shift_required'));
        $this->assertSame(0, SaleInvoice::query()->count());
        $this->assertSame(0, InventoryMovement::query()->count());
        $this->assertSame(10.0, (float) $this->retailVariant->fresh()->quantity);

        Exceptions::assertNothingReported();
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_checkout_with_already_finalized_draft_rolls_back_and_logs_conflict_warning(): void
    {
        $finalized = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'total_amount' => 100.00,
        ]);

        Log::spy();
        Exceptions::fake();

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [
                ['variant_id' => $this->retailVariant->id, 'qty' => 1, 'price_type' => PriceType::Retail->value],
            ], [
                'draft_invoice_id' => $finalized->id,
                'payment_method' => PaymentMethod::Cash->value,
                'is_takeaway' => true,
            ])
            ->assertNotDispatched('checkout-successful')
            ->assertDispatched('play-sound', type: SoundType::Error->value);

        $this->assertLastDangerNotificationBody(DraftInvoiceUnavailableException::alreadySettled()->getMessage());
        $this->assertSame(1, SaleInvoice::query()->count());
        $this->assertSame(100.00, (float) $finalized->fresh()->total_amount);
        $this->assertSame(10.0, (float) $this->retailVariant->fresh()->quantity);

        Exceptions::assertNothingReported();
        Log::shouldNotHaveReceived('error');
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'POS Checkout Conflict'
                && ($ctx['exception'] ?? null) === DraftInvoiceUnavailableException::class
                && ($ctx['draft_invoice_id'] ?? null) === $finalized->id)
            ->once();
    }

    public function test_checkout_real_business_rejections_roll_back_draft_and_preserve_stock(): void
    {
        Log::spy();

        // 1. Wholesale not enabled
        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [
                ['variant_id' => $this->retailVariant->id, 'qty' => 2, 'price_type' => PriceType::Wholesale->value],
            ], [
                'payment_method' => PaymentMethod::Cash->value,
                'is_takeaway' => true,
            ])
            ->assertNotDispatched('checkout-successful')
            ->assertDispatched('play-sound', type: SoundType::Error->value);

        // 2. Wholesale qty below threshold (threshold = 5, qty = 2)
        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [
                ['variant_id' => $this->wholesaleVariant->id, 'qty' => 2, 'price_type' => PriceType::Wholesale->value],
            ], [
                'payment_method' => PaymentMethod::Cash->value,
                'is_takeaway' => true,
            ])
            ->assertNotDispatched('checkout-successful')
            ->assertDispatched('play-sound', type: SoundType::Error->value);

        // 3. Item discount on non-negotiable variant
        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [
                [
                    'variant_id' => $this->retailVariant->id,
                    'qty' => 1,
                    'price_type' => PriceType::Retail->value,
                    'discount_amount' => 2.00,
                    'discount_type' => DiscountType::Fixed->value,
                ],
            ], [
                'payment_method' => PaymentMethod::Cash->value,
                'is_takeaway' => true,
            ])
            ->assertNotDispatched('checkout-successful')
            ->assertDispatched('play-sound', type: SoundType::Error->value);

        // 4. Item discount below minimum price (40 - 15 = 25 < minimum 28)
        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [
                [
                    'variant_id' => $this->wholesaleVariant->id,
                    'qty' => 1,
                    'price_type' => PriceType::Retail->value,
                    'discount_amount' => 15.00,
                    'discount_type' => DiscountType::Fixed->value,
                ],
            ], [
                'payment_method' => PaymentMethod::Cash->value,
                'is_takeaway' => true,
            ])
            ->assertNotDispatched('checkout-successful')
            ->assertDispatched('play-sound', type: SoundType::Error->value);

        $this->assertSame(0, SaleInvoice::query()->count());
        $this->assertSame(0, InventoryMovement::query()->count());
        $this->assertSame(10.0, (float) $this->retailVariant->fresh()->quantity);
        $this->assertSame(20.0, (float) $this->wholesaleVariant->fresh()->quantity);
        Log::shouldNotHaveReceived('error');
    }

    public function test_hold_cart_rejections_preserve_finalized_draft_and_stay_quiet_when_store_unselected(): void
    {
        $finalized = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        Log::spy();

        Livewire::test(PosTerminal::class)
            ->call('holdCart', [
                ['variant_id' => $this->retailVariant->id, 'qty' => 1, 'price_type' => PriceType::Retail->value],
            ], [
                'draft_invoice_id' => $finalized->id,
                'payment_method' => PaymentMethod::Cash->value,
                'is_takeaway' => true,
            ])
            ->assertNotDispatched('cart-held-successful')
            ->assertDispatched('play-sound', type: SoundType::Error->value)
            ->assertSet('heldCartsCount', 0);

        $this->assertSame(1, SaleInvoice::query()->count());
        $this->assertSame(SaleInvoiceStatus::Finalized, $finalized->fresh()->status);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg): bool => $msg === 'POS Hold Cart Conflict')
            ->once();
        Log::shouldNotHaveReceived('error');
    }

    public function test_hold_cart_stays_quiet_when_company_admin_has_no_selected_store(): void
    {
        auth()->logout();

        $companyAdminNoStore = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $companyAdminNoStore->assignRole(Roles::COMPANY_ADMIN->value);
        $this->actingAs($companyAdminNoStore);
        session()->forget($companyAdminNoStore->posActiveStoreSessionKey());

        Log::spy();

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', null)
            ->call('holdCart', [
                ['variant_id' => $this->retailVariant->id, 'qty' => 1, 'price_type' => PriceType::Retail->value],
            ], [
                'payment_method' => PaymentMethod::Cash->value,
                'is_takeaway' => true,
            ])
            ->assertNotDispatched('cart-held-successful')
            ->assertDispatched('play-sound', type: SoundType::Error->value)
            ->assertNotified(__('pos.cart_hold_failed'));

        Log::shouldNotHaveReceived('error');
    }

    public function test_hold_and_resume_draft_step1_business_and_unexpected_failures_keep_db_clean(): void
    {
        $existingDraft = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        Log::spy();
        Exceptions::fake();

        // Step 1 rejected by domain rule (discount on non-negotiable item)
        Livewire::test(PosTerminal::class)
            ->call('holdAndResumeDraft', [
                [
                    'variant_id' => $this->retailVariant->id,
                    'qty' => 1,
                    'price_type' => PriceType::Retail->value,
                    'discount_amount' => 5.00,
                    'discount_type' => DiscountType::Fixed->value,
                ],
            ], [
                'payment_method' => PaymentMethod::Cash->value,
                'is_takeaway' => true,
            ], $existingDraft->id)
            ->assertSet('heldCartsCount', 1)
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && ! array_key_exists('held_invoice_id', $res['data'] ?? []));

        $this->assertSame(1, SaleInvoice::query()->count());
        Exceptions::assertNothingReported();
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'POS Hold and Resume Hold Step Rejected'
                && ($ctx['exception'] ?? null) === SaleInvoiceException::class)
            ->once();

        // Step 1 unexpected Throwable masks message and leaves DB clean
        $secretError = 'SQLSTATE[HY000]: hold step trigger error';
        $mock = Mockery::mock(PosCheckoutService::class)->makePartial();
        $mock->shouldReceive('holdCart')->andThrow(new RuntimeException($secretError));
        $this->instance(PosCheckoutService::class, $mock);

        Livewire::test(PosTerminal::class)
            ->call('holdAndResumeDraft', [
                ['variant_id' => $this->retailVariant->id, 'qty' => 1, 'price_type' => PriceType::Retail->value],
            ], [
                'payment_method' => PaymentMethod::Cash->value,
                'is_takeaway' => true,
            ], $existingDraft->id)
            ->assertNotified(__('pos.cart_hold_failed'))
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('pos.unexpected_error'));

        $this->assertSame(1, SaleInvoice::query()->count());
        Exceptions::assertReported(RuntimeException::class);
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'POS Hold and Resume Hold Step Failed'
                && ($ctx['error'] ?? null) === $secretError)
            ->once();
    }

    public function test_hold_and_resume_draft_step2_unexpected_error_keeps_step1_held_and_returns_held_invoice_id(): void
    {
        $targetDraft = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        $secretError = 'Secret failure rehydrating draft lines';
        $mock = Mockery::mock(PosCheckoutService::class)->makePartial();
        $mock->shouldReceive('getDraftInvoiceForRehydration')->andThrow(new RuntimeException($secretError));
        $this->instance(PosCheckoutService::class, $mock);

        Log::spy();
        Exceptions::fake();
        session()->forget('filament.notifications');

        $response = null;
        Livewire::test(PosTerminal::class)
            ->call('holdAndResumeDraft', [
                ['variant_id' => $this->retailVariant->id, 'qty' => 2, 'price_type' => PriceType::Retail->value],
            ], [
                'payment_method' => PaymentMethod::Cash->value,
                'is_takeaway' => true,
            ], $targetDraft->id)
            ->assertSet('heldCartsCount', 2)
            ->assertReturned(function (array $res) use (&$response): bool {
                $response = $res;

                return $res['success'] === false
                    && $res['message'] === __('pos.unexpected_error')
                    && array_key_exists('resumed_draft', $res['data'] ?? [])
                    && $res['data']['resumed_draft'] === null
                    && is_int($res['data']['held_invoice_id'] ?? null);
            });

        $heldInvoice = SaleInvoice::query()->findOrFail($response['data']['held_invoice_id']);
        $this->assertSame(SaleInvoiceStatus::Draft, $heldInvoice->status);
        $this->assertSame(100.00, (float) $heldInvoice->total_amount);

        // Two notifications sent: success for Step 1 hold + warning for Step 2 unexpected resume failure
        $notifications = array_values(session()->get('filament.notifications', []));
        $this->assertCount(2, $notifications);
        $this->assertSame('success', $notifications[0]['status']);
        $this->assertSame('warning', $notifications[1]['status']);
        $this->assertSame(__('pos.draft_resume_failed'), $notifications[1]['title']);
        $this->assertSame(__('pos.unexpected_error'), $notifications[1]['body']);

        Exceptions::assertReported(RuntimeException::class);
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'POS Hold and Resume Target Failed'
                && ($ctx['held_invoice_id'] ?? null) === $heldInvoice->id
                && ($ctx['error'] ?? null) === $secretError)
            ->once();
    }

    public function test_unmocked_pos_rpcs_enforce_real_conflicts_validation_and_rollback_public_lists(): void
    {
        $finalizedDraft = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $foreignStoreDraft = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->otherStore->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        Log::spy();
        Exceptions::fake();

        // Real draft RPC rejections without mocks (fetchDraftInvoice is migrated to DraftInvoiceUnavailableException)
        Livewire::test(PosTerminal::class)
            ->call('fetchDraftInvoice', $finalizedDraft->id)
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === DraftInvoiceUnavailableException::alreadySettled()->getMessage())
            ->assertNotified(Notification::make()
                ->danger()
                ->title(__('pos.draft_resume_failed'))
                ->body(DraftInvoiceUnavailableException::alreadySettled()->getMessage()))
            ->call('fetchDraftInvoice', $foreignStoreDraft->id)
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === DraftInvoiceUnavailableException::notFound()->getMessage());

        session()->forget('filament.notifications');

        // Real CashShiftService conflict & validation paths
        $shift = CashShiftService::make()->openShift($this->store->id, $this->cashier->id, 100.00);

        Livewire::test(PosTerminal::class)
            ->call('openCashShift', ['opening_float' => 50.00])
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('cash_shift.already_has_open_shift'))
            ->call('recordCashMovement', [
                'type' => CashMovementType::CashIn->value,
                'amount' => -10,
                'reason' => '',
            ])
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && ! empty($res['errors']));

        $this->assertSame(0, CashMovement::query()->count());

        // Simulate concurrent shift close, then attempt movement & close via POS RPCs
        CashShift::query()->whereKey($shift->id)->update([
            'status' => CashShiftStatus::Closed,
            'closed_at' => now(),
            'closed_by' => $this->cashier->id,
        ]);

        Livewire::test(PosTerminal::class)
            ->call('recordCashMovement', [
                'type' => CashMovementType::CashIn->value,
                'amount' => 25.00,
                'reason' => 'Change',
            ])
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('cash_shift.cannot_modify_closed_shift'));

        Exceptions::assertNothingReported();
        Log::shouldNotHaveReceived('error');

        // discardDraftInvoice on settled draft raises DraftInvoiceUnavailableException::alreadySettled(), logs warning, and preserves finalized record
        Livewire::test(PosTerminal::class)
            ->call('discardDraftInvoice', $finalizedDraft->id)
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === DraftInvoiceUnavailableException::alreadySettled()->getMessage())
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('pos.draft_discard_failed'))
                    ->body(DraftInvoiceUnavailableException::alreadySettled()->getMessage())
            );
        $this->assertSame(SaleInvoiceStatus::Finalized, $finalizedDraft->fresh()->status);

        Exceptions::assertNothingReported();
        Log::shouldNotHaveReceived('error');
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'POS Discard Draft Invoice Conflict'
                && ($ctx['invoice_id'] ?? null) === $finalizedDraft->id
                && ($ctx['exception'] ?? null) === DraftInvoiceUnavailableException::class)
            ->once();

        // Public customerList & shippingDestinationList stay unmutated when DB throws inside transaction
        Event::listen('eloquent.creating: '.Customer::class, static function (): void {
            throw new RuntimeException('Trigger rollback customer');
        });
        Event::listen('eloquent.creating: '.ShippingDestination::class, static function (): void {
            throw new RuntimeException('Trigger rollback destination');
        });

        try {
            $component = Livewire::test(PosTerminal::class);
            $initialCustomers = $component->get('customerList');
            $initialDestinations = $component->get('shippingDestinationList');

            $component
                ->call('createCustomer', ['name' => 'Rolled Back Buyer', 'phone' => '01099999999'])
                ->assertReturned(fn (array $res): bool => $res['success'] === false
                    && $res['message'] === __('pos.unexpected_error'))
                ->call('createShippingDestination', [
                    'store_id' => $this->store->id,
                    'name' => 'Rolled Back Zone',
                    'cost' => 20,
                ])
                ->assertReturned(fn (array $res): bool => $res['success'] === false
                    && $res['message'] === __('pos.unexpected_error'));

            $this->assertSame($initialCustomers, $component->get('customerList'));
            $this->assertSame($initialDestinations, $component->get('shippingDestinationList'));
            $this->assertSame(0, Customer::query()->where('name', 'Rolled Back Buyer')->count());
            $this->assertSame(0, ShippingDestination::query()->where('name', 'Rolled Back Zone')->count());
        } finally {
            Event::forget('eloquent.creating: '.Customer::class);
            Event::forget('eloquent.creating: '.ShippingDestination::class);
        }
    }
}
