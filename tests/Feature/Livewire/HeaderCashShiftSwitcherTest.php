<?php

namespace Tests\Feature\Livewire;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\CashMovementType;
use App\Enums\CashShiftStatus;
use App\Enums\CashSource;
use App\Enums\PaymentMethod;
use App\Enums\Roles;
use App\Exceptions\CashShiftException;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\SaleReturnInvoices\Pages\CreateSaleReturnInvoice;
use App\Livewire\HeaderCashShiftSwitcher;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\Company;
use App\Models\SaleInvoice;
use App\Models\Store;
use App\Models\User;
use App\Services\CashShiftService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class HeaderCashShiftSwitcherTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Store $storeA;

    protected Store $storeB;

    protected User $cashierA;

    protected User $managerA;

    protected User $accountant;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true, 'currency_symbol' => 'EGP']);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        setPermissionsTeamId($this->company->id);

        $this->storeA = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_en' => 'Nasr City Branch',
            'name_ar' => 'فرع مدينة نصر',
        ]);

        $this->storeB = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_en' => 'Maadi Branch',
            'name_ar' => 'فرع المعادي',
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

        $this->accountant = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->accountant->assignRole(Roles::ACCOUNTANT->value);

        $this->admin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->admin->assignRole(Roles::COMPANY_ADMIN->value);
    }

    public function test_store_level_cashier_full_lifecycle_and_blind_close_hides_expected_and_variance(): void
    {
        $this->actingAs($this->cashierA);

        $component = Livewire::test(HeaderCashShiftSwitcher::class)
            ->assertSee(__('cash_shift.shift_closed'))
            ->callAction('openShift', [
                'opening_float' => '300.00',
                'notes' => '  Morning drawer  ',
            ])
            ->assertHasNoActionErrors()
            ->assertDispatched('cash-shift-updated')
            ->assertNotified(__('cash_shift.shift_opened_success'))
            ->assertSee(__('cash_shift.shift_open'));

        $shift = CashShift::query()->where('user_id', $this->cashierA->id)->firstOrFail();
        $this->assertSame($this->storeA->id, $shift->store_id);
        $this->assertSame('300.00', $shift->opening_float);
        $this->assertSame('Morning drawer', $shift->notes);

        $component->callAction('recordMovement', [
            'type' => CashMovementType::CashIn->value,
            'amount' => '50.25',
            'reason' => '  Change coins  ',
        ], arguments: ['shift_id' => $shift->id])
            ->assertHasNoActionErrors()
            ->assertDispatched('cash-shift-updated')
            ->assertNotified(__('cash_shift.movement_recorded_success'));

        $movement = CashMovement::query()->where('cash_shift_id', $shift->id)->firstOrFail();
        $this->assertSame('50.25', $movement->amount);
        $this->assertSame('Change coins', $movement->reason);

        // Blind close with shortage (actual 340 vs expected 350.25 -> variance -10.25)
        $component->callAction('closeShift', [
            'actual_cash' => '340.00',
            'notes' => 'End of day',
        ], arguments: ['shift_id' => $shift->id])
            ->assertHasNoActionErrors()
            ->assertDispatched('cash-shift-updated')
            ->assertNotified(FilamentNotification::make()
                ->success()
                ->title(__('cash_shift.count_submitted_blind_title'))
                ->body(__('cash_shift.count_submitted_blind_body')))
            ->assertSee(__('cash_shift.shift_closed'));

        $shift->refresh();
        $this->assertSame(CashShiftStatus::Closed, $shift->status);
        $this->assertSame('350.25', $shift->expected_cash);
        $this->assertSame('340.00', $shift->actual_cash);
        $this->assertSame('-10.25', $shift->variance);
    }

    public function test_manager_with_view_cash_shift_receives_summary_notification_on_close(): void
    {
        $this->actingAs($this->managerA);

        $shift = CashShiftService::make()->openShift($this->storeA->id, $this->managerA->id, 200.00);

        Livewire::test(HeaderCashShiftSwitcher::class)
            ->callAction('closeShift', [
                'actual_cash' => '215.50',
                'notes' => 'Checked drawer',
            ], arguments: ['shift_id' => $shift->id])
            ->assertHasNoActionErrors();

        $notifications = session('filament.notifications', []);
        $lastNotification = end($notifications);
        $this->assertSame(__('cash_shift.shift_closed_success'), $lastNotification['title'] ?? '');
        $this->assertStringContainsString('EGP 200.00', $lastNotification['body'] ?? '');
        $this->assertStringContainsString('EGP 215.50', $lastNotification['body'] ?? '');
        $this->assertStringContainsString('EGP 15.50', $lastNotification['body'] ?? '');
    }

    public function test_company_admin_multi_store_selection_session_default_and_cross_company_protection(): void
    {
        $this->actingAs($this->admin);

        // Persist Store B as last active POS store
        $sessionKey = 'pos_active_store_id_'.$this->company->id.'_'.$this->admin->id;
        session()->put($sessionKey, $this->storeB->id);

        $component = Livewire::test(HeaderCashShiftSwitcher::class)
            ->mountAction('openShift')
            ->assertSchemaStateSet(['store_id' => $this->storeB->id])
            ->callMountedAction(['opening_float' => '400.00'])
            ->assertHasNoActionErrors()
            ->assertSee($this->storeB->name);

        $shiftB = CashShift::query()->where('store_id', $this->storeB->id)->firstOrFail();

        // Open a second shift in Store A -> pill switches to Open Shifts (2)
        $component->callAction('openShift', [
            'store_id' => $this->storeA->id,
            'opening_float' => '250.00',
        ])
            ->assertHasNoActionErrors()
            ->assertSee(__('cash_shift.open_shifts_count', ['count' => 2]));

        $shiftA = CashShift::query()->where('store_id', $this->storeA->id)->firstOrFail();
        $this->assertSame($this->storeA->id, session($sessionKey));

        // Record movement and close Shift A while Shift B stays open
        $component->callAction('recordMovement', [
            'type' => CashMovementType::PettyCashOut->value,
            'amount' => '20.00',
            'reason' => 'Delivery',
        ], arguments: ['shift_id' => $shiftA->id])->assertHasNoActionErrors();

        $component->callAction('closeShift', [
            'actual_cash' => '230.00',
        ], arguments: ['shift_id' => $shiftA->id])->assertHasNoActionErrors();

        $this->assertTrue($shiftA->fresh()->isClosed());
        $this->assertSame('230.00', $shiftA->fresh()->expected_cash);
        $this->assertTrue($shiftB->fresh()->isOpen());

        // Cross-company store attempt is rejected cleanly by Select options validation
        $otherCompany = Company::factory()->create(['is_active' => true]);
        $otherStore = Store::factory()->create(['company_id' => $otherCompany->id]);

        $component->callAction('openShift', [
            'store_id' => $otherStore->id,
            'opening_float' => '100.00',
        ])->assertHasActionErrors(['store_id']);

        $this->assertSame(0, CashShift::withoutGlobalScopes()->where('store_id', $otherStore->id)->count());
    }

    public function test_validation_and_three_tier_error_logging_on_header_shift_actions(): void
    {
        $this->actingAs($this->managerA);

        $component = Livewire::test(HeaderCashShiftSwitcher::class);

        // Invalid opening float values (fresh component per failed modal submit since Halt/validation keeps modal mounted)
        foreach (['-5', '10.123'] as $badFloat) {
            Livewire::test(HeaderCashShiftSwitcher::class)
                ->callAction('openShift', ['opening_float' => $badFloat])
                ->assertHasActionErrors(['opening_float']);
        }

        $shift = CashShiftService::make()->openShift($this->storeA->id, $this->managerA->id, 100.00);

        // Invalid movement amounts
        foreach (['0', '0.004', '12.345'] as $badAmount) {
            Livewire::test(HeaderCashShiftSwitcher::class)
                ->callAction('recordMovement', [
                    'type' => CashMovementType::CashIn->value,
                    'amount' => $badAmount,
                    'reason' => 'Invalid',
                ], arguments: ['shift_id' => $shift->id])
                ->assertHasActionErrors(['amount']);
        }

        // BusinessLogicException -> Log::warning
        Log::spy();
        $component->callAction('openShift', ['opening_float' => '50.00'])
            ->assertNotified(__('cash_shift.open_shift_failed'));
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Header Open Cash Shift Conflict'
                && ($ctx['exception'] ?? null) === CashShiftException::class)
            ->once();

        // Unexpected Exception -> Log::error + report() + generic message
        $mock = Mockery::mock(CashShiftService::class)->makePartial();
        $mock->shouldReceive('recordMovement')->once()->andThrow(new \Exception('SQLSTATE[40001]: secret header crash'));
        $this->instance(CashShiftService::class, $mock);

        Exceptions::fake();
        Livewire::test(HeaderCashShiftSwitcher::class)
            ->callAction('recordMovement', [
                'type' => CashMovementType::CashIn->value,
                'amount' => '10.00',
                'reason' => 'Crash test',
            ], arguments: ['shift_id' => $shift->id])
            ->assertNotified(__('cash_shift.record_movement_failed'));

        Exceptions::assertReported(\Exception::class);
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Header Record Cash Movement Failed'
                && ($ctx['company_id'] ?? null) === $this->company->id
                && ($ctx['store_id'] ?? null) === $this->storeA->id
                && ($ctx['shift_id'] ?? null) === $shift->id
                && ($ctx['user_id'] ?? null) === $this->managerA->id)
            ->once();
    }

    public function test_authorization_panel_render_hook_localization_and_live_sync_with_sale_return_form(): void
    {
        config()->set('app.bilingual_enabled', true);
        // Accountant lacks manage_own_cash_shift -> hidden on Dashboard & actions forbidden
        $this->actingAs($this->accountant);
        $this->get(Dashboard::getUrl())
            ->assertSuccessful()
            ->assertDontSee('mountAction(\'openShift\')', escape: false);

        Livewire::test(HeaderCashShiftSwitcher::class)
            ->assertActionHidden('openShift')
            ->assertActionHidden('recordMovement')
            ->assertActionHidden('closeShift');

        // Manager sees the switcher in Dashboard topbar in both English and Arabic
        $this->actingAs($this->managerA);
        $this->withSession(['locale' => 'en'])
            ->get(Dashboard::getUrl())
            ->assertSuccessful()
            ->assertSee(__('cash_shift.shift_closed', [], 'en'));

        $this->withSession(['locale' => 'ar'])
            ->get(Dashboard::getUrl())
            ->assertSuccessful()
            ->assertSee(__('cash_shift.shift_closed', [], 'ar'));
    }

    public function test_create_sale_return_invoice_syncs_refund_cash_source_on_cash_shift_updated_event(): void
    {
        $this->actingAs($this->admin);

        $invoice = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'payment_method' => PaymentMethod::Cash,
        ]);

        app()->setLocale('en');
        $returnForm = Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm(['invoice_number_input' => $invoice->invoice_number])
            ->assertFormSet([
                'refund_method' => PaymentMethod::Cash,
                'refund_cash_source' => null,
            ]);

        // Open shift -> dispatch cash-shift-updated -> refund_cash_source auto-defaults to Drawer
        $shift = CashShiftService::make()->openShift($this->storeA->id, $this->admin->id, 150.00);
        $returnForm->dispatch('cash-shift-updated')
            ->assertFormSet(['refund_cash_source' => CashSource::Drawer]);

        // Close shift -> dispatch cash-shift-updated -> refund_cash_source resets to null
        CashShiftService::make()->closeShift($shift, $this->admin->id, 150.00);
        $returnForm->dispatch('cash-shift-updated')
            ->assertFormSet(['refund_cash_source' => null]);
    }

    public function test_header_modal_headings_include_store_and_shift_and_reject_ambiguous_multi_shift_calls(): void
    {
        $this->actingAs($this->admin);

        $shiftA = CashShiftService::make()->openShift($this->storeA->id, $this->admin->id, 200.00);
        $shiftB = CashShiftService::make()->openShift($this->storeB->id, $this->admin->id, 300.00);

        $component = Livewire::test(HeaderCashShiftSwitcher::class);

        // Explicit shift_id renders store name and shift ID in modal headings
        $component->mountAction('recordMovement', arguments: ['shift_id' => $shiftB->id]);
        $this->assertSame(
            __('cash_shift.record_movement')." — {$this->storeB->name} (#{$shiftB->id})",
            $component->instance()->getMountedAction()->getModalHeading(),
        );
        $component->unmountAction();

        $component->mountAction('closeShift', arguments: ['shift_id' => $shiftA->id]);
        $this->assertSame(
            __('cash_shift.close_shift')." — {$this->storeA->name} (#{$shiftA->id})",
            $component->instance()->getMountedAction()->getModalHeading(),
        );
        $component->unmountAction();

        // Omitting shift_id when 2 shifts are open fails safely without mutating either shift
        Livewire::test(HeaderCashShiftSwitcher::class)
            ->callAction('recordMovement', [
                'type' => CashMovementType::CashIn->value,
                'amount' => '25.00',
                'reason' => 'Ambiguous shift test',
            ])
            ->assertNotified(__('cash_shift.record_movement_failed'));

        Livewire::test(HeaderCashShiftSwitcher::class)
            ->callAction('closeShift', [
                'actual_cash' => '200.00',
            ])
            ->assertNotified(__('cash_shift.close_shift_failed'));

        $this->assertSame(0, CashMovement::query()->count());
        $this->assertTrue($shiftA->fresh()->isOpen());
        $this->assertTrue($shiftB->fresh()->isOpen());
    }
}
