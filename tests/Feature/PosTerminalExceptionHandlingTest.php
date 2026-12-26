<?php

namespace Tests\Feature;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\Roles;
use App\Enums\SoundType;
use App\Exceptions\CashShiftException;
use App\Exceptions\DraftInvoiceUnavailableException;
use App\Exceptions\InsufficientStockException;
use App\Filament\Pages\PosTerminal;
use App\Models\CashShift;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Services\CashShiftService;
use App\Services\PosCheckoutService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PosTerminalExceptionHandlingTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $store;

    private User $cashier;

    private ProductVariant $variant;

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

        $this->variant = ProductVariant::factory()->withStock(5)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 25.00,
        ]);

        $this->actingAs($this->cashier);
    }

    public function test_unexpected_runtime_exception_in_checkout_is_masked_logged_reported_and_plays_error_sound(): void
    {
        $secretError = 'SQLSTATE[40001]: secret deadlock internals';
        $mock = Mockery::mock(PosCheckoutService::class)->makePartial();
        $mock->shouldReceive('checkout')->andThrow(new RuntimeException($secretError));
        $this->instance(PosCheckoutService::class, $mock);

        Log::spy();
        Exceptions::fake();

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [
                ['variant_id' => $this->variant->id, 'qty' => 1, 'price_type' => 'retail'],
            ], [
                'payment_method' => 'cash',
                'is_takeaway' => true,
            ])
            ->assertDispatched('play-sound', type: SoundType::Error->value)
            ->assertNotified(__('pos.checkout_failed'));

        Exceptions::assertReported(RuntimeException::class);

        Log::shouldHaveReceived('error')
            ->withArgs(function (string $message, array $context) use ($secretError): bool {
                return $message === 'POS Checkout Failed'
                    && ($context['company_id'] ?? null) === $this->company->id
                    && ($context['store_id'] ?? null) === $this->store->id
                    && ($context['user_id'] ?? null) === $this->cashier->id
                    && ($context['exception'] ?? null) === RuntimeException::class
                    && ($context['error'] ?? null) === $secretError
                    && is_string($context['trace'] ?? null);
            })
            ->once();

        $notifications = session()->get('filament.notifications', []);
        foreach ($notifications as $notification) {
            $this->assertStringNotContainsString($secretError, (string) ($notification['body'] ?? ''));
            $this->assertStringNotContainsString($secretError, (string) ($notification['title'] ?? ''));
        }
    }

    public function test_fetch_draft_conflicts_log_warning_without_error_reporting_and_unexpected_errors_mask_rpc_and_actions(): void
    {
        // 1. Draft conflict logs warning and does not emit error report
        $mockDraft = Mockery::mock(PosCheckoutService::class)->makePartial();
        $mockDraft->shouldReceive('getDraftInvoiceForRehydration')
            ->andThrow(DraftInvoiceUnavailableException::alreadySettled());
        $this->instance(PosCheckoutService::class, $mockDraft);

        Log::spy();
        Exceptions::fake();

        $expectedDraftMessage = DraftInvoiceUnavailableException::alreadySettled()->getMessage();

        Livewire::test(PosTerminal::class)
            ->call('fetchDraftInvoice', 999)
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === $expectedDraftMessage);

        Exceptions::assertNothingReported();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'POS Fetch Draft Invoice Conflict'
                && ($ctx['exception'] ?? null) === DraftInvoiceUnavailableException::class
                && ($ctx['invoice_id'] ?? null) === 999)
            ->once();

        // 2. Unexpected Throwable inside holdCart action logs error, reports, plays sound, and masks notification body
        $secretHoldError = 'Secret hold DB lock failure';
        $mockHold = Mockery::mock(PosCheckoutService::class)->makePartial();
        $mockHold->shouldReceive('holdCart')->andThrow(new RuntimeException($secretHoldError));
        $this->instance(PosCheckoutService::class, $mockHold);

        Exceptions::fake();

        Livewire::test(PosTerminal::class)
            ->call('holdCart', [
                ['variant_id' => $this->variant->id, 'qty' => 1, 'price_type' => 'retail'],
            ], ['payment_method' => 'cash', 'is_takeaway' => true])
            ->assertDispatched('play-sound', type: SoundType::Error->value)
            ->assertNotified(__('pos.cart_hold_failed'));

        Exceptions::assertReported(RuntimeException::class);

        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'POS Hold Cart Failed'
                && ($ctx['error'] ?? null) === $secretHoldError)
            ->once();
    }

    public function test_discard_draft_and_get_held_invoices_handle_unexpected_errors_safely(): void
    {
        $mockCheckout = Mockery::mock(PosCheckoutService::class)->makePartial();
        $mockCheckout->shouldReceive('discardDraftInvoice')->andThrow(new RuntimeException('Secret discard failure'));
        $mockCheckout->shouldReceive('getHeldInvoices')->andThrow(new RuntimeException('Secret held list failure'));
        $this->instance(PosCheckoutService::class, $mockCheckout);

        Log::spy();
        Exceptions::fake();

        Livewire::test(PosTerminal::class)
            ->call('discardDraftInvoice', 44)
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('pos.unexpected_error'))
            ->call('getHeldInvoices')
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('pos.unexpected_error'));

        Exceptions::assertReported(RuntimeException::class);
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'POS Discard Draft Invoice Failed'
                && ($ctx['invoice_id'] ?? null) === 44)
            ->once();
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'POS Get Held Invoices Failed'
                && ($ctx['error'] ?? null) === 'Secret held list failure')
            ->once();
    }

    public function test_cash_shift_conflict_logs_resolved_shift_id_context_and_masks_unexpected_errors(): void
    {
        $shift = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'user_id' => $this->cashier->id,
        ]);

        $mockShift = Mockery::mock(CashShiftService::class)->makePartial();
        $mockShift->shouldReceive('getActiveShift')->andReturn($shift);
        $mockShift->shouldReceive('closeShift')->andThrow(CashShiftException::shiftAlreadyClosed());
        $this->instance(CashShiftService::class, $mockShift);

        Log::spy();
        Exceptions::fake();

        Livewire::test(PosTerminal::class)
            ->call('closeCashShift', ['actual_cash' => 100.00, 'notes' => 'End of shift'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('cash_shift.shift_already_closed'));

        Exceptions::assertNothingReported();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'POS Close Cash Shift Conflict'
                && ($ctx['shift_id'] ?? null) === $shift->id
                && ($ctx['exception'] ?? null) === CashShiftException::class)
            ->once();

        // Unexpected failure during openCashShift masks RPC message and logs error
        $mockOpen = Mockery::mock(CashShiftService::class)->makePartial();
        $mockOpen->shouldReceive('openShift')->andThrow(new RuntimeException('Secret open shift DB error'));
        $this->instance(CashShiftService::class, $mockOpen);

        Exceptions::fake();

        Livewire::test(PosTerminal::class)
            ->call('openCashShift', ['opening_float' => 150.00])
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('pos.unexpected_error'));

        Exceptions::assertReported(RuntimeException::class);
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'POS Open Cash Shift Failed'
                && ($ctx['error'] ?? null) === 'Secret open shift DB error')
            ->once();
    }

    public function test_insufficient_stock_in_checkout_logs_no_error_and_renders_domain_title_and_body(): void
    {
        $exception = new InsufficientStockException($this->variant, requested: 99, available: 5);
        $mock = Mockery::mock(PosCheckoutService::class)->makePartial();
        $mock->shouldReceive('checkout')->andThrow($exception);
        $this->instance(PosCheckoutService::class, $mock);

        Log::spy();
        Exceptions::fake();

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [
                ['variant_id' => $this->variant->id, 'qty' => 99, 'price_type' => 'retail'],
            ], [
                'payment_method' => 'cash',
                'is_takeaway' => true,
            ])
            ->assertDispatched('play-sound', type: SoundType::Error->value)
            ->assertNotified(__('pos.insufficient_stock'));

        Exceptions::assertNothingReported();
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_create_customer_and_shipping_destination_handle_unexpected_errors_without_leaking_messages(): void
    {
        Log::spy();
        Exceptions::fake();

        Event::listen('eloquent.creating: '.Customer::class, static function (): void {
            throw new RuntimeException('Secret customer insert trigger failure');
        });
        Event::listen('eloquent.creating: '.ShippingDestination::class, static function (): void {
            throw new RuntimeException('Secret destination trigger failure');
        });

        try {
            Livewire::test(PosTerminal::class)
                ->call('createCustomer', [
                    'name' => 'Walk-in Buyer',
                    'phone' => '01012345678',
                ])
                ->assertReturned(fn (array $res): bool => $res['success'] === false
                    && $res['message'] === __('pos.unexpected_error'))
                ->call('createShippingDestination', [
                    'store_id' => $this->store->id,
                    'name' => 'Downtown Zone',
                    'cost' => 35,
                ])
                ->assertReturned(fn (array $res): bool => $res['success'] === false
                    && $res['message'] === __('pos.unexpected_error'));

            Exceptions::assertReported(RuntimeException::class);
            Log::shouldHaveReceived('error')
                ->withArgs(fn (string $msg): bool => $msg === 'POS Create Customer Failed')
                ->once();
            Log::shouldHaveReceived('error')
                ->withArgs(fn (string $msg): bool => $msg === 'POS Create Shipping Destination Failed')
                ->once();
        } finally {
            Event::forget('eloquent.creating: '.Customer::class);
            Event::forget('eloquent.creating: '.ShippingDestination::class);
        }
    }
}
