<?php

namespace Tests\Feature;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\DTOs\Checkout\CartItemDTO;
use App\DTOs\Checkout\CheckoutMetaDataDTO;
use App\Enums\Roles;
use App\Enums\SaleInvoiceStatus;
use App\Filament\Pages\PosTerminal;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Services\PosCheckoutService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\TestCase;

class PosTerminalPermissionsTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Store $storeA;

    protected Store $storeB;

    protected ProductVariant $variantA;

    protected ProductVariant $variantB;

    protected Customer $customerA;

    protected ShippingDestination $destinationA;

    protected ShippingDestination $destinationB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        setPermissionsTeamId($this->company->id);

        $this->storeA = Store::factory()->create(['company_id' => $this->company->id]);
        $this->storeB = Store::factory()->create(['company_id' => $this->company->id]);

        $taxClass = TaxClass::factory()->create(['company_id' => $this->company->id]);

        $categoryA = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
        ]);
        $productA = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'category_id' => $categoryA->id,
            'tax_class_id' => $taxClass->id,
        ]);
        $uomA = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
        ]);
        $this->variantA = ProductVariant::factory()->withStock(50)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $productA->id,
            'uom_id' => $uomA->id,
            'retail_price' => 25.00,
        ]);

        $categoryB = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
        ]);
        $productB = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'category_id' => $categoryB->id,
            'tax_class_id' => $taxClass->id,
        ]);
        $uomB = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
        ]);
        $this->variantB = ProductVariant::factory()->withStock(30)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'product_id' => $productB->id,
            'uom_id' => $uomB->id,
            'retail_price' => 40.00,
        ]);

        $this->customerA = Customer::factory()->create(['company_id' => $this->company->id]);

        $this->destinationA = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name' => 'Destination Store A',
            'cost' => 15.00,
        ]);
        $this->destinationB = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'name' => 'Destination Store B',
            'cost' => 30.00,
        ]);
    }

    private function createUserWithRole(?Roles $role, ?int $storeId = null, array $extraPermissions = [], ?Company $company = null): User
    {
        auth()->logout();

        $targetCompany = $company ?? $this->company;

        /** @var User $user */
        $user = User::factory()->create([
            'company_id' => $targetCompany->id,
            'store_id' => $storeId,
            'is_active' => true,
        ]);

        setPermissionsTeamId($targetCompany->id);

        if ($role) {
            $user->assignRole($role->value);
        }

        if ($extraPermissions !== []) {
            $user->givePermissionTo($extraPermissions);
        }

        return $user;
    }

    public function test_company_admin_store_manager_and_cashier_can_access_pos_terminal(): void
    {
        $admin = $this->createUserWithRole(Roles::COMPANY_ADMIN, null);
        $manager = $this->createUserWithRole(Roles::STORE_MANAGER, $this->storeA->id);
        $cashier = $this->createUserWithRole(Roles::CASHIER, $this->storeA->id);

        foreach ([$admin, $manager, $cashier] as $authorizedUser) {
            $this->actingAs($authorizedUser);
            setPermissionsTeamId($this->company->id);

            $this->assertTrue(PosTerminal::canAccess());
            $this->get(PosTerminal::getUrl())->assertSuccessful();
            Livewire::test(PosTerminal::class)->assertSuccessful();
        }
    }

    public function test_stock_clerk_accountant_and_unprivileged_users_cannot_access_pos_terminal(): void
    {
        $stockClerk = $this->createUserWithRole(Roles::STOCK_CLERK, $this->storeA->id);
        $accountant = $this->createUserWithRole(Roles::ACCOUNTANT, null);
        $unprivileged = $this->createUserWithRole(null, $this->storeA->id);

        foreach ([$stockClerk, $accountant, $unprivileged] as $unauthorizedUser) {
            $this->actingAs($unauthorizedUser);
            setPermissionsTeamId($this->company->id);

            $this->assertFalse(PosTerminal::canAccess());
            $this->get(PosTerminal::getUrl())->assertForbidden();
            Livewire::test(PosTerminal::class)->assertForbidden();
        }
    }

    public function test_user_without_company_cannot_access_pos_terminal(): void
    {
        /** @var User $user */
        $user = User::factory()->create([
            'company_id' => null,
            'store_id' => null,
            'is_active' => true,
        ]);

        $this->actingAs($user);

        $this->assertFalse(PosTerminal::canAccess());
        Livewire::test(PosTerminal::class)->assertForbidden();
    }

    public function test_cashier_can_checkout_hold_create_customer_and_resume_but_cannot_discard_draft(): void
    {
        $cashier = $this->createUserWithRole(Roles::CASHIER, $this->storeA->id);
        $this->actingAs($cashier);
        setPermissionsTeamId($this->company->id);

        $component = Livewire::test(PosTerminal::class);
        $this->assertTrue($component->instance()->canCheckout);
        $this->assertTrue($component->instance()->canHoldCart);
        $this->assertTrue($component->instance()->canCreateCustomer);
        $this->assertTrue($component->instance()->canPrintReceipt);
        $this->assertFalse($component->instance()->canDiscardDraft);
        $component->assertDontSeeHtml('@click="confirmDiscardHeldCart(inv)"');

        $cart = [[
            'variant_id' => $this->variantA->id,
            'name' => $this->variantA->full_qualified_name,
            'price_type' => 'retail',
            'qty' => 2,
        ]];

        // Hold cart
        $component->call('holdCart', $cart, [
            'payment_method' => 'cash',
            'shipping_cost' => 0,
            'hold_reference' => 'Cashier Held',
        ])->assertDispatched('cart-held-successful');

        $draft = SaleInvoice::where('store_id', $this->storeA->id)->draft()->firstOrFail();

        // Attempt to discard draft directly via Livewire (must fail — Cashier lacks delete_sale_invoice)
        $discardResult = $component->instance()->discardDraftInvoice($draft->id);
        $this->assertFalse($discardResult['success']);
        $this->assertSame(__('pos.unauthorized_action'), $discardResult['message']);
        $this->assertDatabaseHas('sale_invoices', ['id' => $draft->id]);

        // Create customer inline
        $customerResult = $component->instance()->createCustomer(['name' => 'Walk-in VIP']);
        $this->assertTrue($customerResult['success']);
        $this->assertDatabaseHas('customers', ['company_id' => $this->company->id, 'name' => 'Walk-in VIP']);

        // Resume and finalize held draft
        $component->call('processCheckout', $cart, [
            'payment_method' => 'cash',
            'shipping_cost' => 0,
            'draft_invoice_id' => $draft->id,
        ])->assertDispatched('checkout-successful');

        $this->assertSame(SaleInvoiceStatus::Finalized, $draft->fresh()->status);
    }

    public function test_store_manager_can_discard_held_draft(): void
    {
        $manager = $this->createUserWithRole(Roles::STORE_MANAGER, $this->storeA->id);
        $this->actingAs($manager);
        setPermissionsTeamId($this->company->id);

        $draft = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variantA->id, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->storeA->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Manager Discard Test',
            ]),
            $manager->id
        );

        $component = Livewire::test(PosTerminal::class);
        $this->assertTrue($component->instance()->canDiscardDraft);

        $result = $component->instance()->discardDraftInvoice($draft->id);
        $this->assertTrue($result['success']);
        $this->assertDatabaseMissing('sale_invoices', ['id' => $draft->id]);
    }

    public function test_user_with_access_pos_only_cannot_bypass_ui_to_call_mutation_methods(): void
    {
        $posViewer = $this->createUserWithRole(null, $this->storeA->id, ['access_pos']);
        $this->actingAs($posViewer);
        setPermissionsTeamId($this->company->id);

        $draft = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variantA->id, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->storeA->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Protected Draft',
            ]),
            $posViewer->id
        );

        $cart = [[
            'variant_id' => $this->variantA->id,
            'name' => $this->variantA->full_qualified_name,
            'price_type' => 'retail',
            'qty' => 1,
        ]];

        $component = Livewire::test(PosTerminal::class);
        $this->assertFalse($component->instance()->canCheckout);
        $this->assertFalse($component->instance()->canHoldCart);
        $this->assertFalse($component->instance()->canDiscardDraft);
        $this->assertFalse($component->instance()->canCreateCustomer);
        $this->assertFalse($component->instance()->canPrintReceipt);

        $component->call('processCheckout', $cart, ['payment_method' => 'cash', 'shipping_cost' => 0])
            ->assertNotDispatched('checkout-successful')
            ->assertNotified(__('pos.checkout_failed'));

        $component->call('holdCart', $cart, ['payment_method' => 'cash', 'shipping_cost' => 0])
            ->assertNotDispatched('cart-held-successful')
            ->assertNotified(__('pos.cart_hold_failed'));

        $swapResult = $component->instance()->holdAndResumeDraft($cart, ['payment_method' => 'cash', 'shipping_cost' => 0], $draft->id);
        $this->assertFalse($swapResult['success']);
        $this->assertSame(__('pos.unauthorized_action'), $swapResult['message']);

        $discardResult = $component->instance()->discardDraftInvoice($draft->id);
        $this->assertFalse($discardResult['success']);
        $this->assertSame(__('pos.unauthorized_action'), $discardResult['message']);

        $customerResult = $component->instance()->createCustomer(['name' => 'Unauthorized Customer']);
        $this->assertFalse($customerResult['success']);
        $this->assertSame(__('pos.unauthorized_action'), $customerResult['message']);

        $this->assertSame(1, SaleInvoice::where('store_id', $this->storeA->id)->count());
        $this->assertDatabaseMissing('customers', ['name' => 'Unauthorized Customer']);
        $this->assertSame(50.0, (float) $this->variantA->fresh()->quantity);
    }

    public function test_user_without_finalize_permission_can_hold_but_cannot_checkout(): void
    {
        $draftOnlyUser = $this->createUserWithRole(null, $this->storeA->id, ['access_pos', 'create_sale_invoice']);
        $this->actingAs($draftOnlyUser);
        setPermissionsTeamId($this->company->id);

        $cart = [[
            'variant_id' => $this->variantA->id,
            'name' => $this->variantA->full_qualified_name,
            'price_type' => 'retail',
            'qty' => 2,
        ]];

        $component = Livewire::test(PosTerminal::class);

        $component->call('holdCart', $cart, ['payment_method' => 'cash', 'shipping_cost' => 0])
            ->assertDispatched('cart-held-successful');

        $component->call('processCheckout', $cart, ['payment_method' => 'cash', 'shipping_cost' => 0])
            ->assertNotDispatched('checkout-successful')
            ->assertNotified(__('pos.checkout_failed'));

        $this->assertSame(0, SaleInvoice::where('store_id', $this->storeA->id)->where('status', SaleInvoiceStatus::Finalized)->count());
        $this->assertSame(50.0, (float) $this->variantA->fresh()->quantity);
    }

    public function test_user_without_update_sale_invoice_cannot_overwrite_existing_draft(): void
    {
        $createOnlyUser = $this->createUserWithRole(null, $this->storeA->id, [
            'access_pos',
            'create_sale_invoice',
            'finalize_sale_invoice',
        ]);
        $this->actingAs($createOnlyUser);
        setPermissionsTeamId($this->company->id);

        $existingDraft = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variantA->id, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->storeA->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Existing Draft',
            ]),
            $createOnlyUser->id
        );

        $cart = [[
            'variant_id' => $this->variantA->id,
            'name' => $this->variantA->full_qualified_name,
            'price_type' => 'retail',
            'qty' => 3,
        ]];

        $component = Livewire::test(PosTerminal::class);

        $component->call('holdCart', $cart, [
            'payment_method' => 'cash',
            'shipping_cost' => 0,
            'draft_invoice_id' => $existingDraft->id,
        ])->assertNotDispatched('cart-held-successful')
            ->assertNotified(__('pos.cart_hold_failed'));

        $component->call('processCheckout', $cart, [
            'payment_method' => 'cash',
            'shipping_cost' => 0,
            'draft_invoice_id' => $existingDraft->id,
        ])->assertNotDispatched('checkout-successful')
            ->assertNotified(__('pos.checkout_failed'));

        $this->assertSame(SaleInvoiceStatus::Draft, $existingDraft->fresh()->status);
        $this->assertSame(1.0, (float) $existingDraft->items()->first()->quantity);
    }

    public function test_company_admin_cannot_inject_cross_store_variants_or_shipping_destinations(): void
    {
        $admin = $this->createUserWithRole(Roles::COMPANY_ADMIN, null);
        $this->actingAs($admin);
        setPermissionsTeamId($this->company->id);

        Livewire::test(PosTerminal::class)
            ->call('changeStore', $this->storeA->id)
            ->assertRedirect(PosTerminal::getUrl());

        $component = Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->storeA->id);

        // Attempt to sell Store B's variant while active register is Store A
        $component->call('processCheckout', [[
            'variant_id' => $this->variantB->id,
            'name' => $this->variantB->full_qualified_name,
            'price_type' => 'retail',
            'qty' => 1,
        ]], [
            'payment_method' => 'cash',
            'shipping_cost' => 0,
        ])->assertNotDispatched('checkout-successful')
            ->assertNotified(__('pos.checkout_failed'));

        // Attempt to attach Store B's shipping destination while active register is Store A
        $component->call('processCheckout', [[
            'variant_id' => $this->variantA->id,
            'name' => $this->variantA->full_qualified_name,
            'price_type' => 'retail',
            'qty' => 1,
        ]], [
            'payment_method' => 'cash',
            'shipping_destination_id' => $this->destinationB->id,
            'shipping_cost' => 30,
        ])->assertNotDispatched('checkout-successful')
            ->assertNotified(__('pos.checkout_failed'));

        $this->assertSame(30.0, (float) $this->variantB->fresh()->quantity);
        $this->assertSame(50.0, (float) $this->variantA->fresh()->quantity);
        $this->assertSame(0, SaleInvoice::count());
    }

    public function test_user_cannot_inject_customer_from_another_company(): void
    {
        $otherCompany = Company::factory()->create(['is_active' => true]);
        $otherCompanyCustomer = Customer::factory()->create(['company_id' => $otherCompany->id]);

        $cashier = $this->createUserWithRole(Roles::CASHIER, $this->storeA->id);
        $this->actingAs($cashier);
        setPermissionsTeamId($this->company->id);

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [[
                'variant_id' => $this->variantA->id,
                'name' => $this->variantA->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 1,
            ]], [
                'payment_method' => 'cash',
                'customer_id' => $otherCompanyCustomer->id,
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('checkout-successful')
            ->assertNotified(__('pos.checkout_failed'));

        $this->assertSame(0, SaleInvoice::where('company_id', $this->company->id)->count());
    }

    public function test_print_route_enforces_permission_and_store_company_isolation(): void
    {
        $cashierA = $this->createUserWithRole(Roles::CASHIER, $this->storeA->id);
        $this->actingAs($cashierA);
        setPermissionsTeamId($this->company->id);

        $invoiceA = PosCheckoutService::make()->checkout(
            [CartItemDTO::fromArray(['variant_id' => $this->variantA->id, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->storeA->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'customer_id' => $this->customerA->id,
            ]),
            $cashierA->id
        );

        // Cashier in Store A can print Store A's invoice
        $this->get(route('invoice.print', ['type' => 'sale_invoice', 'id' => $invoiceA->id, 'size' => 'thermal']))
            ->assertSuccessful();

        // Cashier in Store B gets 404 for Store A's invoice
        $cashierB = $this->createUserWithRole(Roles::CASHIER, $this->storeB->id);
        $this->actingAs($cashierB);
        setPermissionsTeamId($this->company->id);

        $this->get(route('invoice.print', ['type' => 'sale_invoice', 'id' => $invoiceA->id, 'size' => 'thermal']))
            ->assertNotFound();

        // User with access_pos ONLY (no view_sale_invoice) gets 403
        $posNoPrint = $this->createUserWithRole(null, $this->storeA->id, ['access_pos']);
        $this->actingAs($posNoPrint);
        setPermissionsTeamId($this->company->id);

        $this->get(route('invoice.print', ['type' => 'sale_invoice', 'id' => $invoiceA->id, 'size' => 'thermal']))
            ->assertForbidden();

        // User in a completely different company gets 404
        $otherCompany = Company::factory()->create(['is_active' => true]);
        app(CreateDefaultCompanyRolesAction::class)->execute($otherCompany);
        $otherCashier = $this->createUserWithRole(Roles::COMPANY_ADMIN, null, [], $otherCompany);
        $this->actingAs($otherCashier);
        setPermissionsTeamId($otherCompany->id);

        $this->get(route('invoice.print', ['type' => 'sale_invoice', 'id' => $invoiceA->id, 'size' => 'thermal']))
            ->assertNotFound();
    }

    public function test_store_id_is_locked_against_client_tampering_while_company_admin_can_switch_via_change_store(): void
    {
        $cashier = $this->createUserWithRole(Roles::CASHIER, $this->storeA->id);
        $this->actingAs($cashier);
        setPermissionsTeamId($this->company->id);

        $cashierComponent = Livewire::test(PosTerminal::class);
        $this->assertSame($this->storeA->id, $cashierComponent->get('storeId'));

        try {
            $cashierComponent->set('storeId', $this->storeB->id);
            $this->fail('Expected CannotUpdateLockedPropertyException when mutating locked storeId from client.');
        } catch (CannotUpdateLockedPropertyException) {
            $this->assertSame($this->storeA->id, $cashierComponent->get('storeId'));
        }

        // Company Admin can still switch stores server-side via changeStore()
        $admin = $this->createUserWithRole(Roles::COMPANY_ADMIN, null);
        $this->actingAs($admin);
        setPermissionsTeamId($this->company->id);

        Livewire::test(PosTerminal::class)
            ->call('changeStore', $this->storeB->id)
            ->assertRedirect(PosTerminal::getUrl());

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->storeB->id);
    }

    public function test_validate_checkout_payload_rejects_mismatched_store_or_company_id(): void
    {
        $otherCompany = Company::factory()->create(['is_active' => true]);

        $cashier = $this->createUserWithRole(Roles::CASHIER, $this->storeA->id);
        $this->actingAs($cashier);
        setPermissionsTeamId($this->company->id);

        $component = Livewire::test(PosTerminal::class);
        $method = new ReflectionMethod(PosTerminal::class, 'validateCheckoutPayload');
        $method->setAccessible(true);

        $cart = [[
            'variant_id' => $this->variantA->id,
            'qty' => 1,
            'price_type' => 'retail',
        ]];

        // Mismatched store_id (Store B while user/component is locked to Store A)
        try {
            $method->invoke($component->instance(), $cart, [
                'store_id' => $this->storeB->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
            ]);
            $this->fail('Expected ValidationException for mismatched meta.store_id.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('meta.store_id', $e->errors());
        }

        // Mismatched company_id
        try {
            $method->invoke($component->instance(), $cart, [
                'store_id' => $this->storeA->id,
                'company_id' => $otherCompany->id,
                'payment_method' => 'cash',
            ]);
            $this->fail('Expected ValidationException for mismatched meta.company_id.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('meta.company_id', $e->errors());
        }
    }
}
