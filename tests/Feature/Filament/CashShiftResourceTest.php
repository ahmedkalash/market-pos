<?php

namespace Tests\Feature\Filament;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\CashMovementType;
use App\Enums\CashShiftStatus;
use App\Enums\Roles;
use App\Exceptions\CashShiftException;
use App\Filament\Pages\StoreSettingsPage;
use App\Filament\Resources\CashShifts\CashShiftResource;
use App\Filament\Resources\CashShifts\Pages\ListCashShifts;
use App\Filament\Resources\CashShifts\Pages\ViewCashShift;
use App\Models\CashShift;
use App\Models\Company;
use App\Models\Store;
use App\Models\User;
use App\Services\CashShiftService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CashShiftResourceTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Store $storeA;

    protected Store $storeB;

    protected User $admin;

    protected User $managerA;

    protected User $accountant;

    protected User $cashierA;

    protected User $cashierB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true, 'currency_symbol' => 'EGP']);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        setPermissionsTeamId($this->company->id);

        $this->storeA = Store::factory()->create(['company_id' => $this->company->id, 'phone' => '+201000000001', 'require_open_shift' => false]);
        $this->storeB = Store::factory()->create(['company_id' => $this->company->id, 'phone' => '+201000000002', 'require_open_shift' => false]);

        $this->admin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->admin->assignRole(Roles::COMPANY_ADMIN->value);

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

        $this->cashierA = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $this->cashierA->assignRole(Roles::CASHIER->value);

        $this->cashierB = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'is_active' => true,
        ]);
        $this->cashierB->assignRole(Roles::CASHIER->value);
    }

    public function test_authorization_and_store_scoping_for_cash_shift_resource(): void
    {
        $shiftA = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'user_id' => $this->cashierA->id,
        ]);
        $shiftB = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'user_id' => $this->cashierB->id,
        ]);

        // Cashier must not access back-office CashShiftResource
        $this->actingAs($this->cashierA);
        $this->get(CashShiftResource::getUrl('index'))->assertForbidden();
        $this->get(CashShiftResource::getUrl('view', ['record' => $shiftA]))->assertForbidden();

        // Accountant can view list & details (read-only)
        $this->actingAs($this->accountant);
        Livewire::test(ListCashShifts::class)
            ->assertCanSeeTableRecords([$shiftA, $shiftB]);
        $this->get(CashShiftResource::getUrl('view', ['record' => $shiftA]))->assertSuccessful();

        // Store Manager only sees shifts from their assigned store (Store A)
        $this->actingAs($this->managerA);
        Livewire::test(ListCashShifts::class)
            ->assertCanSeeTableRecords([$shiftA])
            ->assertCanNotSeeTableRecords([$shiftB]);

        // Company Admin sees all company stores' shifts
        $this->actingAs($this->admin);
        Livewire::test(ListCashShifts::class)
            ->assertCanSeeTableRecords([$shiftA, $shiftB]);
    }

    public function test_manager_can_force_close_open_shift_from_table_action(): void
    {
        $this->actingAs($this->cashierA);
        $shift = CashShiftService::make()->openShift($this->storeA->id, $this->cashierA->id, 500.00);
        CashShiftService::make()->recordMovement($shift, $this->cashierA->id, CashMovementType::CashIn, 100.00, 'Change');

        // Accountant has no force_close_cash_shift permission -> action hidden
        $this->actingAs($this->accountant);
        Livewire::test(ListCashShifts::class)
            ->assertActionHidden(TestAction::make('force_close')->table($shift));

        // Manager force-closes open shift with actual cash 580 (Expected = 600, Variance = -20)
        $this->actingAs($this->managerA);
        Livewire::test(ListCashShifts::class)
            ->assertSee(__('cash_shift.table_description'))
            ->assertActionVisible(TestAction::make('force_close')->table($shift))
            ->callAction(TestAction::make('force_close')->table($shift), [
                'actual_cash' => '580',
                'notes' => 'Cashier left early',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified()
            ->assertActionHidden(TestAction::make('force_close')->table($shift));

        $shift->refresh();
        $this->assertSame(CashShiftStatus::Closed, $shift->status);
        $this->assertNull($shift->open_lock);
        $this->assertSame($this->managerA->id, $shift->closed_by);
        $this->assertSame('600.00', $shift->expected_cash);
        $this->assertSame('580.00', $shift->actual_cash);
        $this->assertSame('-20.00', $shift->variance);
        $this->assertSame('Cashier left early', $shift->notes);
    }

    public function test_view_cash_shift_page_displays_breakdown_and_supports_force_close(): void
    {
        $this->actingAs($this->cashierA);
        $shift = CashShiftService::make()->openShift($this->storeA->id, $this->cashierA->id, 300.00);
        CashShiftService::make()->recordMovement($shift, $this->cashierA->id, CashMovementType::PettyCashOut, 40.00, 'Cleaning supplies');

        $this->actingAs($this->managerA);

        Livewire::test(ViewCashShift::class, ['record' => $shift->getKey()])
            ->assertSee('Cleaning supplies')
            ->assertSee(__('cash_shift.reconciliation_description'))
            ->assertSee(__('cash_shift.payment_breakdown_description'))
            ->assertSee(__('cash_shift.helpers.expected_cash'))
            ->assertSee(__('cash_shift.helpers.invoices_count'))
            ->assertSee(__('cash_shift.variance_verdict_pending'))
            ->assertSee('- EGP 40.00')
            ->assertActionVisible('force_close')
            ->callAction('force_close', [
                'actual_cash' => '260.00',
                'notes' => 'Verified at view page',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified()
            ->assertSee(__('cash_shift.variance_verdict_balanced'))
            ->assertActionHidden('force_close');

        $shift->refresh();
        $this->assertSame(CashShiftStatus::Closed, $shift->status);
        $this->assertSame('260.00', $shift->expected_cash);
        $this->assertSame('0.00', $shift->variance);
    }

    public function test_view_and_list_cash_shifts_display_short_and_over_variance_verdicts_and_net_movements(): void
    {
        $this->actingAs($this->managerA);
        $shortShift = CashShiftService::make()->openShift($this->storeA->id, $this->cashierA->id, 500.00);
        CashShiftService::make()->recordMovement($shortShift, $this->cashierA->id, CashMovementType::CashIn, 120.00, 'Float top-up');
        CashShiftService::make()->recordMovement($shortShift, $this->cashierA->id, CashMovementType::PettyCashOut, 20.00, 'Delivery');
        $shortShift = CashShiftService::make()->closeShift($shortShift, $this->managerA->id, 584.75);

        $overShift = CashShiftService::make()->openShift($this->storeA->id, $this->cashierA->id, 200.00);
        $overShift = CashShiftService::make()->closeShift($overShift, $this->managerA->id, 225.00);

        Livewire::test(ListCashShifts::class)
            ->assertSee('- EGP 15.25 — '.__('cash_shift.variance_short'))
            ->assertSee('+ EGP 25.00 — '.__('cash_shift.variance_over'));

        Livewire::test(ViewCashShift::class, ['record' => $shortShift->getKey()])
            ->assertSee('+ EGP 100.00')
            ->assertSee('- EGP 15.25 — '.__('cash_shift.variance_short'))
            ->assertSee(__('cash_shift.variance_verdict_short', ['amount' => 'EGP 15.25']));

        Livewire::test(ViewCashShift::class, ['record' => $overShift->getKey()])
            ->assertSee('EGP 0.00')
            ->assertSee('+ EGP 25.00 — '.__('cash_shift.variance_over'))
            ->assertSee(__('cash_shift.variance_verdict_over', ['amount' => 'EGP 25.00']));
    }

    public function test_store_settings_page_saves_require_open_shift_toggle(): void
    {
        $this->actingAs($this->managerA);

        $this->assertFalse($this->storeA->fresh()->requiresOpenShift());

        Livewire::test(StoreSettingsPage::class)
            ->assertFormSet(['require_open_shift' => false])
            ->fillForm(['require_open_shift' => true])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->assertTrue($this->storeA->fresh()->requiresOpenShift());

        Livewire::test(StoreSettingsPage::class)
            ->fillForm(['require_open_shift' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse($this->storeA->fresh()->requiresOpenShift());
    }

    public function test_cross_company_isolation_read_only_guards_stock_clerk_forbidden_and_navigation_badge(): void
    {
        $shiftAOpen = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'user_id' => $this->cashierA->id,
            'status' => CashShiftStatus::Open,
            'open_lock' => 1,
        ]);
        CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'user_id' => $this->cashierA->id,
            'status' => CashShiftStatus::Closed,
            'open_lock' => null,
            'closed_at' => now(),
        ]);
        $shiftBOpen = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'user_id' => $this->cashierB->id,
            'status' => CashShiftStatus::Open,
            'open_lock' => 1,
        ]);

        // Read-only immutability guards
        $this->assertFalse(CashShiftResource::canCreate());
        $this->assertFalse(CashShiftResource::canEdit($shiftAOpen));
        $this->assertFalse(CashShiftResource::canDelete($shiftAOpen));
        $this->assertFalse(CashShiftResource::canDeleteAny());

        // Navigation badge reflects only open shifts within the user's scope
        $this->actingAs($this->admin);
        $this->assertSame('2', CashShiftResource::getNavigationBadge());

        $this->actingAs($this->managerA);
        $this->assertSame('1', CashShiftResource::getNavigationBadge());

        // Stock Clerk cannot access CashShiftResource
        $stockClerk = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $stockClerk->assignRole(Roles::STOCK_CLERK->value);

        $this->actingAs($stockClerk);
        $this->get(CashShiftResource::getUrl('index'))->assertForbidden();
        $this->get(CashShiftResource::getUrl('view', ['record' => $shiftAOpen]))->assertForbidden();

        // Another company's admin cannot see, view, or count Company A's shifts
        $otherCompany = Company::factory()->create(['is_active' => true]);
        app(CreateDefaultCompanyRolesAction::class)->execute($otherCompany);
        setPermissionsTeamId($otherCompany->id);

        $otherAdmin = User::factory()->create([
            'company_id' => $otherCompany->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $otherAdmin->assignRole(Roles::COMPANY_ADMIN->value);

        $this->actingAs($otherAdmin);
        $this->assertNull(CashShiftResource::getNavigationBadge());
        Livewire::test(ListCashShifts::class)
            ->assertCanNotSeeTableRecords([$shiftAOpen, $shiftBOpen]);
        $this->get(CashShiftResource::getUrl('view', ['record' => $shiftAOpen]))->assertNotFound();
    }

    public function test_table_filters_filter_by_store_cashier_status_variance_state_and_opened_at_range(): void
    {
        $openStoreA = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'user_id' => $this->cashierA->id,
            'status' => CashShiftStatus::Open,
            'open_lock' => 1,
            'opened_at' => now()->subDays(5),
        ]);

        $shortStoreA = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'user_id' => $this->cashierA->id,
            'status' => CashShiftStatus::Closed,
            'open_lock' => null,
            'expected_cash' => 200.00,
            'actual_cash' => 180.00,
            'variance' => -20.00,
            'opened_at' => now()->subDays(3),
            'closed_at' => now()->subDays(3)->addHours(4),
        ]);

        $overStoreB = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'user_id' => $this->cashierB->id,
            'status' => CashShiftStatus::Closed,
            'open_lock' => null,
            'expected_cash' => 100.00,
            'actual_cash' => 115.00,
            'variance' => 15.00,
            'opened_at' => now()->subDays(1),
            'closed_at' => now()->subDays(1)->addHours(4),
        ]);

        $balancedStoreB = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'user_id' => $this->cashierB->id,
            'status' => CashShiftStatus::Closed,
            'open_lock' => null,
            'expected_cash' => 300.00,
            'actual_cash' => 300.00,
            'variance' => 0.00,
            'opened_at' => now(),
            'closed_at' => now(),
        ]);

        $this->actingAs($this->admin);

        Livewire::test(ListCashShifts::class)
            ->filterTable('store_id', [$this->storeA->id])
            ->assertCanSeeTableRecords([$openStoreA, $shortStoreA])
            ->assertCanNotSeeTableRecords([$overStoreB, $balancedStoreB])
            ->resetTableFilters()
            ->filterTable('user_id', [$this->cashierB->id])
            ->assertCanSeeTableRecords([$overStoreB, $balancedStoreB])
            ->assertCanNotSeeTableRecords([$openStoreA, $shortStoreA])
            ->resetTableFilters()
            ->filterTable('status', CashShiftStatus::Open->value)
            ->assertCanSeeTableRecords([$openStoreA])
            ->assertCanNotSeeTableRecords([$shortStoreA, $overStoreB, $balancedStoreB])
            ->resetTableFilters()
            ->filterTable('variance_state', ['state' => 'short'])
            ->assertCanSeeTableRecords([$shortStoreA])
            ->assertCanNotSeeTableRecords([$openStoreA, $overStoreB, $balancedStoreB])
            ->filterTable('variance_state', ['state' => 'over'])
            ->assertCanSeeTableRecords([$overStoreB])
            ->assertCanNotSeeTableRecords([$openStoreA, $shortStoreA, $balancedStoreB])
            ->filterTable('variance_state', ['state' => 'balanced'])
            ->assertCanSeeTableRecords([$balancedStoreB])
            ->assertCanNotSeeTableRecords([$openStoreA, $shortStoreA, $overStoreB])
            ->filterTable('variance_state', ['state' => 'non_zero'])
            ->assertCanSeeTableRecords([$shortStoreA, $overStoreB])
            ->assertCanNotSeeTableRecords([$openStoreA, $balancedStoreB])
            ->resetTableFilters()
            ->filterTable('opened_at', [
                'opened_from' => now()->subDays(4)->format('Y-m-d'),
                'opened_until' => now()->subDays(1)->format('Y-m-d'),
            ])
            ->assertCanSeeTableRecords([$shortStoreA, $overStoreB])
            ->assertCanNotSeeTableRecords([$openStoreA, $balancedStoreB]);
    }

    public function test_force_close_rejects_negative_actual_cash_handles_already_closed_conflict_and_logs_unexpected_errors(): void
    {
        $this->actingAs($this->cashierA);
        $shift = CashShiftService::make()->openShift($this->storeA->id, $this->cashierA->id, 250.00);

        // 1. Negative actual_cash fails form validation
        $this->actingAs($this->managerA);
        Livewire::test(ListCashShifts::class)
            ->callAction(TestAction::make('force_close')->table($shift), [
                'actual_cash' => '-10',
                'notes' => 'Negative test',
            ])
            ->assertHasActionErrors(['actual_cash']);

        $this->assertTrue($shift->fresh()->isOpen());

        // 2. Unexpected Throwable inside CashShiftService::closeShift logs structured context, reports, and hides raw error
        $rawException = new RuntimeException('SQLSTATE[40001]: secret deadlock trace');
        $mockService = Mockery::mock(CashShiftService::class);
        $mockService->shouldReceive('getShiftBreakdown')->andReturn([
            'expected_cash' => 250.00,
        ]);
        $mockService->shouldReceive('closeShift')->once()->andThrow($rawException);
        $this->instance(CashShiftService::class, $mockService);

        Exceptions::fake();
        Log::spy();

        Livewire::test(ListCashShifts::class)
            ->callAction(TestAction::make('force_close')->table($shift), [
                'actual_cash' => '250',
                'notes' => 'DB failure test',
            ])
            ->assertNotified(__('cash_shift.force_close_failed'));

        Exceptions::assertReported(RuntimeException::class);
        Log::shouldHaveReceived('error')
            ->withArgs(function (string $message, array $context) use ($shift): bool {
                return $message === 'Force Close Cash Shift Failed'
                    && ($context['company_id'] ?? null) === $this->company->id
                    && ($context['store_id'] ?? null) === $this->storeA->id
                    && ($context['shift_id'] ?? null) === $shift->id
                    && ($context['closed_by'] ?? null) === $this->managerA->id
                    && ($context['exception'] ?? null) === RuntimeException::class;
            })
            ->once();

        // 3. Race conflict: shift closed concurrently inside closeShift() -> BusinessLogicException logged at warning
        $conflictMock = Mockery::mock(CashShiftService::class);
        $conflictMock->shouldReceive('getShiftBreakdown')->andReturn([
            'expected_cash' => 250.00,
        ]);
        $conflictMock->shouldReceive('closeShift')->once()->andThrow(CashShiftException::shiftAlreadyClosed());
        $this->instance(CashShiftService::class, $conflictMock);

        Log::spy();

        Livewire::test(ListCashShifts::class)
            ->callAction(TestAction::make('force_close')->table($shift), [
                'actual_cash' => '250',
                'notes' => 'Late force close',
            ])
            ->assertNotified(__('cash_shift.force_close_failed'));

        Log::shouldHaveReceived('warning')
            ->withArgs(function (string $message, array $context) use ($shift): bool {
                return $message === 'Force Close Cash Shift Conflict'
                    && ($context['shift_id'] ?? null) === $shift->id;
            })
            ->once();
    }
}
