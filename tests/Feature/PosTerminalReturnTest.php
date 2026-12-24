<?php

namespace Tests\Feature;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\PaymentMethod;
use App\Enums\Roles;
use App\Enums\SaleInvoiceReturnStatus;
use App\Enums\SaleInvoiceStatus;
use App\Filament\Pages\PosTerminal;
use App\Filament\Resources\SaleReturnInvoices\SaleReturnInvoiceResource;
use App\Models\Company;
use App\Models\Customer;
use App\Models\SaleInvoice;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Js;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PosTerminalReturnTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Store $storeA;

    protected Store $storeB;

    protected User $admin;

    protected User $managerA;

    protected User $cashierA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true, 'currency_symbol' => 'EGP']);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        setPermissionsTeamId($this->company->id);

        $this->storeA = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_en' => 'Store Alpha',
            'name_ar' => 'فرع ألفا',
            'phone' => '+201000000011',
            'pos_require_open_shift' => false,
            'back_office_require_open_shift' => false,
        ]);

        $this->storeB = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_en' => 'Store Beta',
            'name_ar' => 'فرع بيتا',
            'phone' => '+201000000022',
            'pos_require_open_shift' => false,
            'back_office_require_open_shift' => true,
        ]);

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

        $this->cashierA = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $this->cashierA->assignRole(Roles::CASHIER->value);
    }

    public function test_return_button_and_rpcs_enforce_create_sale_return_permission(): void
    {
        $invoice = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'invoice_number' => 'SI-PERM-001',
        ]);

        // Restricted POS user without create_sale_return -> header button hidden & RPCs blocked
        $restrictedRole = Role::create([
            'name' => 'pos_without_returns',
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
            ->assertDontSee('@click.stop="openSaleReturnModal()"', escape: false)
            ->call('lookupReturnableInvoice', $invoice->invoice_number)
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'))
            ->call('getRecentReturnableInvoices')
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'));

        // Cashier & Store Manager have create_sale_return -> header button visible
        foreach ([$this->cashierA, $this->managerA] as $authorizedUser) {
            $this->actingAs($authorizedUser);
            Livewire::test(PosTerminal::class)
                ->assertSee('@click.stop="openSaleReturnModal()"', escape: false)
                ->assertSee(':disabled="!storeId"', escape: false)
                ->assertSee(Js::from(__('pos.select_store_first'))->toHtml(), escape: false)
                ->assertSee('FilamentNotification', escape: false)
                ->assertSee(__('pos.sale_return_btn'));
        }
    }

    public function test_lookup_returnable_invoice_handles_valid_partial_trimmed_and_invalid_states(): void
    {
        $this->actingAs($this->managerA);
        $customer = Customer::factory()->create(['company_id' => $this->company->id, 'name' => 'Return Buyer']);

        $finalizedInvoice = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'SI-2026-000100',
            'payment_method' => PaymentMethod::Card,
            'return_status' => SaleInvoiceReturnStatus::None,
            'total_amount' => 350.25,
        ]);

        $partialInvoice = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'invoice_number' => 'SI-2026-000101',
            'return_status' => SaleInvoiceReturnStatus::PartiallyReturned,
            'total_amount' => 120.00,
        ]);

        $draftInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'invoice_number' => 'SI-2026-000102',
            'status' => SaleInvoiceStatus::Draft,
        ]);

        $fullyReturnedInvoice = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'invoice_number' => 'SI-2026-000103',
            'return_status' => SaleInvoiceReturnStatus::FullyReturned,
        ]);

        $expectedUrl = SaleReturnInvoiceResource::getUrl('create', ['original_invoice_id' => $finalizedInvoice->id]);

        Livewire::test(PosTerminal::class)
            // 1. Blank input -> field validation error under invoice_number
            ->call('lookupReturnableInvoice', '   ')
            ->assertReturned(fn (array $res): bool => $res['success'] === false && isset($res['errors']['invoice_number']))
            // 2. Non-existent invoice
            ->call('lookupReturnableInvoice', 'SI-MISSING-999')
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('pos.return_invoice_not_found', ['number' => 'SI-MISSING-999']))
            // 3. Draft / held invoice
            ->call('lookupReturnableInvoice', $draftInvoice->invoice_number)
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('pos.return_invoice_is_draft', ['number' => $draftInvoice->invoice_number]))
            // 4. Fully returned invoice
            ->call('lookupReturnableInvoice', $fullyReturnedInvoice->invoice_number)
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('pos.return_invoice_fully_returned', ['number' => $fullyReturnedInvoice->invoice_number]))
            // 5. Finalized invoice with surrounding whitespace -> success + exact pre-filled URL
            ->call('lookupReturnableInvoice', "  {$finalizedInvoice->invoice_number}  ")
            ->assertReturned(function (array $res) use ($finalizedInvoice, $expectedUrl): bool {
                $invoice = $res['data']['invoice'] ?? [];

                return $res['success'] === true
                    && ($invoice['id'] ?? null) === $finalizedInvoice->id
                    && ($invoice['customer_name'] ?? null) === 'Return Buyer'
                    && (float) ($invoice['total_amount'] ?? 0) === 350.25
                    && ($invoice['is_different_store'] ?? null) === false
                    && ($invoice['is_partially_returned'] ?? null) === false
                    && ($invoice['return_url'] ?? null) === $expectedUrl;
            })
            // 6. Partially returned invoice -> allowed + flagged
            ->call('lookupReturnableInvoice', $partialInvoice->invoice_number)
            ->assertReturned(fn (array $res): bool => $res['success'] === true
                && ($res['data']['invoice']['is_partially_returned'] ?? false) === true);
    }

    public function test_lookup_enforces_store_and_company_tenant_boundaries(): void
    {
        $storeBInvoice = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'invoice_number' => 'SI-STORE-B-001',
        ]);

        // Create another company's invoice completely outside tenant boundary
        $otherCompany = Company::factory()->create(['is_active' => true]);
        $otherStore = Store::factory()->create(['company_id' => $otherCompany->id, 'phone' => '+201000000099']);
        $otherCompanyInvoice = SaleInvoice::factory()->finalized()->create([
            'company_id' => $otherCompany->id,
            'store_id' => $otherStore->id,
            'invoice_number' => 'SI-OTHER-CO-001',
        ]);

        // Store Manager A cannot look up Store B's invoice
        $this->actingAs($this->managerA);
        Livewire::test(PosTerminal::class)
            ->call('lookupReturnableInvoice', $storeBInvoice->invoice_number)
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('pos.return_invoice_not_found', ['number' => $storeBInvoice->invoice_number]));

        // Company Admin (active on Store A) can find Store B's invoice flagged as different store
        $this->actingAs($this->admin);
        Livewire::test(PosTerminal::class)
            ->call('changeStore', $this->storeA->id)
            ->assertRedirect(PosTerminal::getUrl());

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->storeA->id)
            ->call('lookupReturnableInvoice', $storeBInvoice->invoice_number)
            ->assertReturned(fn (array $res): bool => $res['success'] === true
                && ($res['data']['invoice']['is_different_store'] ?? false) === true
                && ($res['data']['invoice']['store_name'] ?? null) === $this->storeB->name)
            // Company Admin must NOT find another company's invoice
            ->call('lookupReturnableInvoice', $otherCompanyInvoice->invoice_number)
            ->assertReturned(fn (array $res): bool => $res['success'] === false);
    }

    public function test_get_recent_returnable_invoices_limits_to_six_for_active_store_only(): void
    {
        $this->actingAs($this->managerA);

        $createdIds = [];
        for ($i = 1; $i <= 8; $i++) {
            $inv = SaleInvoice::factory()->finalized()->create([
                'company_id' => $this->company->id,
                'store_id' => $this->storeA->id,
                'invoice_number' => sprintf('SI-RECENT-%03d', $i),
                'return_status' => $i === 8 ? SaleInvoiceReturnStatus::PartiallyReturned : SaleInvoiceReturnStatus::None,
                'finalized_at' => now()->subMinutes(20 - $i),
            ]);
            $createdIds[] = $inv->id;
        }

        // Noise records that must NOT appear
        SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'return_status' => SaleInvoiceReturnStatus::FullyReturned,
            'finalized_at' => now(),
        ]);
        SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'finalized_at' => now(),
        ]);

        $expectedIds = array_reverse(array_slice($createdIds, -6));

        Livewire::test(PosTerminal::class)
            ->call('getRecentReturnableInvoices')
            ->assertReturned(function (array $res) use ($expectedIds): bool {
                $invoices = $res['data']['invoices'] ?? [];

                return $res['success'] === true
                    && count($invoices) === 6
                    && array_column($invoices, 'id') === $expectedIds;
            });
    }

    public function test_back_office_require_open_shift_syncs_on_mount_and_store_switch(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(PosTerminal::class)
            ->call('changeStore', $this->storeA->id)
            ->assertRedirect(PosTerminal::getUrl());

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->storeA->id)
            ->assertSet('backOfficeRequireOpenShift', false)
            ->call('changeStore', $this->storeB->id)
            ->assertRedirect(PosTerminal::getUrl());

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->storeB->id)
            ->assertSet('backOfficeRequireOpenShift', true);
    }

    public function test_lookup_unexpected_exception_logs_error_and_returns_generic_message(): void
    {
        $this->actingAs($this->managerA);

        SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'invoice_number' => 'SI-CRASH-001',
        ]);

        Exceptions::fake();
        Log::spy();

        Event::listen('eloquent.retrieved: '.SaleInvoice::class, function (): void {
            throw new RuntimeException('Simulated DB crash');
        });

        try {
            Livewire::test(PosTerminal::class)
                ->call('lookupReturnableInvoice', 'SI-CRASH-001')
                ->assertReturned(fn (array $res): bool => $res['success'] === false
                    && $res['message'] === __('pos.unexpected_error'));

            Exceptions::assertReported(RuntimeException::class);
            Log::shouldHaveReceived('error')
                ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'POS Lookup Returnable Invoice Failed'
                    && ($ctx['company_id'] ?? null) === $this->company->id
                    && ($ctx['store_id'] ?? null) === $this->storeA->id
                    && ($ctx['invoice_number'] ?? null) === 'SI-CRASH-001')
                ->once();
        } finally {
            Event::forget('eloquent.retrieved: '.SaleInvoice::class);
        }
    }
}
