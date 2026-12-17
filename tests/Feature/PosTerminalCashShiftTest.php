<?php

namespace Tests\Feature;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\CashMovementType;
use App\Enums\CashShiftStatus;
use App\Enums\PaymentMethod;
use App\Enums\Roles;
use App\Filament\Pages\PosTerminal;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Services\CashShiftService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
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
            'require_open_shift' => true,
        ]);

        $this->storeB = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_en' => 'Downtown Branch',
            'name_ar' => 'فرع وسط البلد',
            'require_open_shift' => false,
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

        $component = Livewire::test(PosTerminal::class)
            ->call('changeStore', $this->storeA->id)
            ->assertSet('storeId', $this->storeA->id)
            ->assertSet('requireOpenShift', true)
            ->assertSet('activeShift.id', $shiftA->id)
            ->assertCount('activeShiftMovements', 1);

        // Switching to store B (no open shift, require_open_shift = false) resets shift context cleanly
        $component->call('changeStore', $this->storeB->id)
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
}
