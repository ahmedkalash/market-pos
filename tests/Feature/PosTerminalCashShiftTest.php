<?php

namespace Tests\Feature;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\CashMovementType;
use App\Enums\CashShiftStatus;
use App\Enums\CashSource;
use App\Enums\PaymentMethod;
use App\Enums\Roles;
use App\Enums\SaleReturnStatus;
use App\Filament\Pages\PosTerminal;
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
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PosTerminalCashShiftTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Store $storeA;

    protected Store $storeB;

    protected User $cashier;

    protected User $manager;

    protected User $admin;

    protected ProductVariant $variantA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true, 'currency_symbol' => 'EGP']);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        setPermissionsTeamId($this->company->id);

        $this->storeA = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_en' => 'Main Branch',
            'name_ar' => 'الفرع الرئيسي',
            'pos_require_open_shift' => true,
        ]);

        $this->storeB = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_en' => 'Downtown Branch',
            'name_ar' => 'فرع وسط البلد',
            'pos_require_open_shift' => false,
        ]);

        $this->cashier = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $this->cashier->assignRole(Roles::CASHIER->value);

        $this->manager = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $this->manager->assignRole(Roles::STORE_MANAGER->value);

        $this->admin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->admin->assignRole(Roles::COMPANY_ADMIN->value);

        $taxClass = TaxClass::factory()->create(['company_id' => $this->company->id, 'rate' => 0]);
        $category = ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'category_id' => $category->id,
            'tax_class_id' => $taxClass->id,
        ]);
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $this->variantA = ProductVariant::factory()->withStock(50)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 50.00,
        ]);
    }

    public function test_cashier_can_open_record_movement_checkout_and_close_shift_blindly(): void
    {
        $this->actingAs($this->cashier);

        $component = Livewire::test(PosTerminal::class)
            ->assertSet('requireOpenShift', true)
            ->assertSet('activeShift', null)
            ->call('openCashShift', [
                'opening_float' => '400',
                'notes' => '  Morning drawer  ',
            ])
            ->assertReturned(fn (array $res): bool => $res['success'] === true && (float) ($res['data']['shift']['opening_float'] ?? -1) === 400.0);

        $shift = CashShift::query()->where('user_id', $this->cashier->id)->firstOrFail();
        $this->assertSame('Morning drawer', $shift->notes);
        $this->assertSame(1, $shift->open_lock);
        $this->assertMatchesRegularExpression('/^\d{2}:\d{2} (AM|PM)$/', $component->get('activeShift.opened_at_time'));
        $this->assertMatchesRegularExpression('/^\d{2}-\d{2}-\d{4} \d{2}:\d{2} (AM|PM)$/', $component->get('activeShift.opened_at_formatted'));

        $component->call('recordCashMovement', [
            'type' => CashMovementType::PettyCashOut->value,
            'amount' => '35.50',
            'reason' => '  Courier tip  ',
        ])->assertReturned(fn (array $res): bool => $res['success'] === true && count($res['data']['movements'] ?? []) === 1);

        $movement = CashMovement::query()->where('cash_shift_id', $shift->id)->firstOrFail();
        $this->assertSame('Courier tip', $movement->reason);
        $this->assertSame('35.50', $movement->amount);
        $this->assertMatchesRegularExpression('/^\d{2}-\d{2}-\d{4} \d{2}:\d{2} (AM|PM)$/', $component->get('activeShiftMovements.0.created_at_formatted'));

        // Checkout inside open shift links invoice to shift
        $component->call('processCheckout', [
            [
                'variant_id' => $this->variantA->id,
                'qty' => 2,
                'price_type' => 'retail',
            ],
        ], [
            'payment_method' => PaymentMethod::Cash->value,
        ])->assertDispatched('checkout-successful');

        // Expected cash: 400 + 100 - 35.50 = 464.50
        // Cashier closes blindly with 464.50 -> summary MUST stay hidden (show_summary = false, summary = null)
        $component->call('closeCashShift', [
            'actual_cash' => '464.50',
            'notes' => 'End of shift',
        ])->assertReturned(function (array $res): bool {
            return $res['success'] === true
                && ($res['data']['show_summary'] ?? null) === false
                && array_key_exists('summary', $res['data'])
                && $res['data']['summary'] === null;
        });

        $shift->refresh();
        $this->assertSame(CashShiftStatus::Closed, $shift->status);
        $this->assertNull($shift->open_lock);
        $this->assertSame('464.50', $shift->expected_cash);
        $this->assertSame('0.00', $shift->variance);
        $component->assertSet('activeShift', null);
        $component->assertSet('activeShiftMovements', []);
    }

    public function test_manager_with_view_cash_shift_receives_post_close_reconciliation_summary(): void
    {
        $this->actingAs($this->manager);

        $component = Livewire::test(PosTerminal::class)
            ->call('openCashShift', ['opening_float' => '250'])
            ->assertReturned(fn (array $res): bool => $res['success'] === true);

        $component->call('recordCashMovement', [
            'type' => CashMovementType::CashIn->value,
            'amount' => '50',
            'reason' => 'Extra coins',
        ])->assertReturned(fn (array $res): bool => $res['success'] === true);

        $component->call('closeCashShift', [
            'actual_cash' => '290',
        ])->assertReturned(function (array $res): bool {
            $summary = $res['data']['summary'] ?? null;

            return $res['success'] === true
                && ($res['data']['show_summary'] ?? false) === true
                && is_array($summary)
                && (float) $summary['opening_float'] === 250.0
                && (float) $summary['cash_in'] === 50.0
                && (float) $summary['expected_cash'] === 300.0
                && (float) $summary['actual_cash'] === 290.0
                && (float) $summary['variance'] === -10.0;
        });
    }

    public function test_user_without_manage_own_cash_shift_permission_is_blocked_from_shift_rpcs(): void
    {
        setPermissionsTeamId($this->company->id);
        $restrictedRole = Role::create([
            'name' => 'restricted_pos',
            'company_id' => $this->company->id,
            'guard_name' => 'web',
        ]);
        $restrictedRole->syncPermissions(['access_pos']);

        $restrictedUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $restrictedUser->assignRole($restrictedRole);

        $this->actingAs($restrictedUser);

        $component = Livewire::test(PosTerminal::class);

        $component->call('openCashShift', ['opening_float' => '100'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'));

        $component->call('recordCashMovement', [
            'type' => CashMovementType::CashIn->value,
            'amount' => '20',
            'reason' => 'Test',
        ])->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'));

        $component->call('closeCashShift', ['actual_cash' => '100'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'));

        $this->assertDatabaseCount('cash_shifts', 0);
    }

    public function test_invalid_shift_inputs_return_validation_errors_without_persisting(): void
    {
        $this->actingAs($this->cashier);

        $component = Livewire::test(PosTerminal::class);

        $component->call('openCashShift', ['opening_float' => '-5'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && isset($res['errors']['opening_float']));

        $component->call('openCashShift', ['opening_float' => null])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && isset($res['errors']['opening_float']));

        $component->call('openCashShift', ['opening_float' => '100'])
            ->assertReturned(fn (array $res): bool => $res['success'] === true);

        $component->call('recordCashMovement', [
            'type' => CashMovementType::CashIn->value,
            'amount' => '0',
            'reason' => 'Zero test',
        ])->assertReturned(fn (array $res): bool => $res['success'] === false && isset($res['errors']['amount']));

        $component->call('recordCashMovement', [
            'type' => CashMovementType::CashIn->value,
            'amount' => '25',
            'reason' => '',
        ])->assertReturned(fn (array $res): bool => $res['success'] === false && isset($res['errors']['reason']));

        $component->call('closeCashShift', ['actual_cash' => 'abc'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && isset($res['errors']['actual_cash']));

        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertSame(CashShiftStatus::Open, CashShift::firstOrFail()->status);
    }

    public function test_company_admin_store_switch_synchronizes_require_open_shift_and_active_shift(): void
    {
        $this->actingAs($this->admin);
        $shiftA = CashShiftService::make()->openShift($this->storeA->id, $this->admin->id, 150.00);
        CashShiftService::make()->recordMovement($shiftA, $this->admin->id, CashMovementType::CashIn, 25.00, 'Float adjust');

        Livewire::test(PosTerminal::class)
            ->call('changeStore', $this->storeA->id)
            ->assertRedirect(PosTerminal::getUrl());

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->storeA->id)
            ->assertSet('requireOpenShift', true)
            ->assertSet('activeShift.id', $shiftA->id)
            ->assertCount('activeShiftMovements', 1)
            // Switching to store B (no open shift, require_open_shift = false) redirects and resets shift context cleanly
            ->call('changeStore', $this->storeB->id)
            ->assertRedirect(PosTerminal::getUrl());

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->storeB->id)
            ->assertSet('requireOpenShift', false)
            ->assertSet('activeShift', null)
            ->assertSet('activeShiftMovements', []);
    }

    public function test_pos_terminal_renders_localized_shift_controls_in_english_and_arabic(): void
    {
        $this->actingAs($this->cashier);

        app()->setLocale('en');
        Livewire::test(PosTerminal::class)
            ->assertSee(__('cash_shift.shift_open', [], 'en'))
            ->assertSee(__('cash_shift.shift_closed', [], 'en'))
            ->assertSee(__('cash_shift.register_closed_banner', [], 'en'));

        app()->setLocale('ar');
        Livewire::test(PosTerminal::class)
            ->assertSee(__('cash_shift.shift_open', [], 'ar'))
            ->assertSee(__('cash_shift.shift_closed', [], 'ar'))
            ->assertSee(__('cash_shift.register_closed_banner', [], 'ar'));
    }

    public function test_shift_validation_rejects_sub_cent_three_decimal_and_scientific_notation_inputs(): void
    {
        $this->actingAs($this->cashier);

        $component = Livewire::test(PosTerminal::class);

        foreach (['10.123', '1e4'] as $invalidFloat) {
            $component->call('openCashShift', ['opening_float' => $invalidFloat])
                ->assertReturned(fn (array $res): bool => $res['success'] === false && isset($res['errors']['opening_float']));
        }

        $component->call('openCashShift', ['opening_float' => '100.25'])
            ->assertReturned(fn (array $res): bool => $res['success'] === true);

        foreach (['0.004', '12.345', '1e3'] as $invalidMovementAmount) {
            $component->call('recordCashMovement', [
                'type' => CashMovementType::CashIn->value,
                'amount' => $invalidMovementAmount,
                'reason' => 'Invalid decimal format',
            ])->assertReturned(fn (array $res): bool => $res['success'] === false && isset($res['errors']['amount']));
        }

        foreach (['50.999', '2e2'] as $invalidActualCash) {
            $component->call('closeCashShift', ['actual_cash' => $invalidActualCash])
                ->assertReturned(fn (array $res): bool => $res['success'] === false && isset($res['errors']['actual_cash']));
        }

        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertSame(CashShiftStatus::Open, CashShift::firstOrFail()->status);
    }

    public function test_closed_shift_movement_returns_closed_shift_message_and_unauthorized_rpcs_do_not_send_duplicate_toast(): void
    {
        $this->actingAs($this->cashier);

        // No open shift -> recordCashMovement returns cannot_modify_closed_shift (not checkout-specific open_shift_required)
        Livewire::test(PosTerminal::class)
            ->call('recordCashMovement', [
                'type' => CashMovementType::CashDrop->value,
                'amount' => '50.00',
                'reason' => 'Safe drop',
            ])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('cash_shift.cannot_modify_closed_shift'));

        // Unauthorized user calling shift modal RPCs receives RpcResponse error WITHOUT duplicate Filament toast
        setPermissionsTeamId($this->company->id);
        $restrictedRole = Role::create([
            'name' => 'no_shift_pos',
            'company_id' => $this->company->id,
            'guard_name' => 'web',
        ]);
        $restrictedRole->syncPermissions(['access_pos']);

        $restrictedUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $restrictedUser->assignRole($restrictedRole);

        $this->actingAs($restrictedUser);

        Livewire::test(PosTerminal::class)
            ->call('openCashShift', ['opening_float' => '100'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'))
            ->assertNotNotified();
    }

    public function test_pos_checkout_blocked_when_require_open_shift_enabled_and_mid_session_toggle_syncs_state(): void
    {
        // Start with pos_require_open_shift = false
        $this->storeA->update(['pos_require_open_shift' => false]);
        $this->actingAs($this->cashier);

        $component = Livewire::test(PosTerminal::class)
            ->assertSet('requireOpenShift', false)
            ->assertSet('activeShift', null);

        // Manager enables pos_require_open_shift mid-session
        $this->storeA->update(['pos_require_open_shift' => true]);

        // Cashier tries to checkout without an open shift -> blocked, stock untouched, requireOpenShift synced to true
        $component->call('processCheckout', [
            [
                'variant_id' => $this->variantA->id,
                'qty' => 2,
                'price_type' => 'retail',
            ],
        ], [
            'payment_method' => PaymentMethod::Cash->value,
        ])
            ->assertNotDispatched('checkout-successful')
            ->assertNotified(__('pos.checkout_failed'))
            ->assertSet('requireOpenShift', true);

        $this->assertEquals(50.0, (float) $this->variantA->fresh()->quantity);
    }

    public function test_company_admin_without_selected_store_receives_select_store_error_on_shift_rpcs(): void
    {
        $this->actingAs($this->admin);

        $component = Livewire::test(PosTerminal::class)
            ->assertSet('storeId', null);

        $component->call('openCashShift', ['opening_float' => '100'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.select_store_first'));

        $component->call('recordCashMovement', [
            'type' => CashMovementType::CashIn->value,
            'amount' => '10',
            'reason' => 'Coins',
        ])->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.select_store_first'));

        $component->call('closeCashShift', ['actual_cash' => '100'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.select_store_first'));
    }

    public function test_duplicate_open_double_close_and_mid_session_manager_force_close_sync_pos_shift_state(): void
    {
        $this->actingAs($this->cashier);

        $component = Livewire::test(PosTerminal::class);

        // Calling close before any shift is open returns shift_already_closed
        $component->call('closeCashShift', ['actual_cash' => '0'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('cash_shift.shift_already_closed'));

        // Open shift -> duplicate open returns already_has_open_shift and keeps activeShift intact
        $component->call('openCashShift', ['opening_float' => '200'])
            ->assertReturned(fn (array $res): bool => $res['success'] === true);

        $shift = CashShift::firstOrFail();

        $component->call('openCashShift', ['opening_float' => '300'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('cash_shift.already_has_open_shift'))
            ->assertSet('activeShift.id', $shift->id);

        // Manager force-closes the cashier's shift mid-session
        $this->actingAs($this->manager);
        CashShiftService::make()->closeShift($shift, $this->manager->id, 200.00, 'Force closed mid-session');

        // Cashier tries to record a movement on their stale POS session -> receives error and shift state resets cleanly
        $this->actingAs($this->cashier);
        $component->call('recordCashMovement', [
            'type' => CashMovementType::PettyCashOut->value,
            'amount' => '15.00',
            'reason' => 'Late expense',
        ])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('cash_shift.cannot_modify_closed_shift'))
            ->assertSet('activeShift', null)
            ->assertSet('activeShiftMovements', []);
    }

    public function test_locked_shift_properties_cannot_be_tampered_from_client(): void
    {
        $this->actingAs($this->cashier);

        foreach ([
            ['requireOpenShift', false],
            ['activeShift', ['id' => 999]],
            ['activeShiftMovements', [['id' => 1, 'amount' => 10]]],
        ] as [$property, $payload]) {
            try {
                Livewire::test(PosTerminal::class)->set($property, $payload);
                $this->fail("Expected CannotUpdateLockedPropertyException when mutating locked property [{$property}].");
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_unexpected_exception_in_shift_rpcs_logs_structured_context_reports_and_hides_raw_error(): void
    {
        $this->actingAs($this->cashier);
        $shift = CashShiftService::make()->openShift($this->storeA->id, $this->cashier->id, 100.00);

        $component = Livewire::test(PosTerminal::class);

        $rawDbException = new RuntimeException('SQLSTATE[HY000]: secret internal database detail');

        $mockService = Mockery::mock(CashShiftService::class);
        $mockService->shouldReceive('openShift')->once()->andThrow($rawDbException);
        $mockService->shouldReceive('getActiveShift')->twice()->andReturn($shift);
        $mockService->shouldReceive('recordMovement')->once()->andThrow($rawDbException);
        $mockService->shouldReceive('closeShift')->once()->andThrow($rawDbException);

        $this->instance(CashShiftService::class, $mockService);

        Exceptions::fake();
        Log::spy();

        $component->call('openCashShift', ['opening_float' => '100'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unexpected_error'));

        $component->call('recordCashMovement', [
            'type' => CashMovementType::CashIn->value,
            'amount' => '10.00',
            'reason' => 'Test',
        ])->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unexpected_error'));

        $component->call('closeCashShift', ['actual_cash' => '100'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unexpected_error'));

        Exceptions::assertReportedCount(3);
        Log::shouldHaveReceived('error')
            ->withArgs(function (string $message, array $context): bool {
                return isset($context['company_id'], $context['store_id'], $context['user_id'], $context['exception'])
                    && $context['company_id'] === $this->company->id
                    && $context['store_id'] === $this->storeA->id
                    && $context['user_id'] === $this->cashier->id
                    && $context['exception'] === RuntimeException::class;
            })
            ->times(3);
    }

    public function test_pos_renders_manual_cash_refund_helper_text_and_manager_close_summary_includes_returns(): void
    {
        $this->actingAs($this->manager);

        app()->setLocale('en');
        Livewire::test(PosTerminal::class)
            ->assertSee(__('cash_shift.cash_refund_manual_helper', [], 'en'));

        app()->setLocale('ar');
        Livewire::test(PosTerminal::class)
            ->assertSee(__('cash_shift.cash_refund_manual_helper', [], 'ar'));

        app()->setLocale('en');
        $component = Livewire::test(PosTerminal::class)
            ->call('openCashShift', ['opening_float' => '300'])
            ->assertReturned(fn (array $res): bool => $res['success'] === true);

        $shift = CashShift::query()->where('user_id', $this->manager->id)->firstOrFail();
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
        ]);

        SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'cash_shift_id' => $shift->id,
            'original_invoice_id' => $invoice->id,
            'status' => SaleReturnStatus::Finalized,
            'refund_method' => PaymentMethod::Cash,
            'refund_cash_source' => CashSource::Drawer,
            'total_refund_amount' => 50.00,
        ]);
        SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'cash_shift_id' => $shift->id,
            'original_invoice_id' => $invoice->id,
            'status' => SaleReturnStatus::Finalized,
            'refund_method' => PaymentMethod::Card,
            'refund_cash_source' => null,
            'total_refund_amount' => 25.00,
        ]);

        $component->call('closeCashShift', ['actual_cash' => '250.00'])
            ->assertReturned(function (array $res): bool {
                $summary = $res['data']['summary'] ?? null;

                return $res['success'] === true
                    && ($res['data']['show_summary'] ?? false) === true
                    && is_array($summary)
                    && (float) $summary['cash_refund_drawer'] === 50.0
                    && (float) $summary['card_refunds'] === 25.0
                    && (float) $summary['total_refunds'] === 75.0
                    && (int) $summary['returns_count'] === 2
                    && (float) $summary['expected_cash'] === 250.0
                    && (float) $summary['variance'] === 0.0;
            });
    }
}
