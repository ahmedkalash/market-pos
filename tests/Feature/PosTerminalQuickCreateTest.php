<?php

namespace Tests\Feature;

use App\Filament\Pages\PosTerminal;
use App\Models\Company;
use App\Models\InvoiceExtraItemPreset;
use App\Models\SaleInvoice;
use App\Models\Store;
use App\Models\User;
use Livewire\Livewire;

class PosTerminalQuickCreateTest extends PosTerminalTestCase
{
    public function test_create_shipping_destination_fails_with_multiple_validation_errors(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(PosTerminal::class);
        $result = $component->instance()->createShippingDestination([
            'name' => '',
            'cost' => -10.00,
        ]);

        $this->assertIsArray($result);
        $this->assertFalse($result['success']);
        $this->assertNull($result['data']);
        $this->assertArrayHasKey('name', $result['errors']);
        $this->assertArrayHasKey('cost', $result['errors']);
        $this->assertContains(__('pos.destination_name_required'), $result['errors']['name']);
        $this->assertContains(__('pos.cost_must_be_positive'), $result['errors']['cost']);
    }

    public function test_create_shipping_destination_fails_with_non_numeric_cost(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(PosTerminal::class);
        $result = $component->instance()->createShippingDestination([
            'name' => 'Alexandria Port',
            'cost' => 'invalid-abc',
        ]);

        $this->assertIsArray($result);
        $this->assertFalse($result['success']);
        $this->assertNull($result['data']);
        $this->assertArrayHasKey('cost', $result['errors']);
        $this->assertContains(__('pos.cost_must_be_number'), $result['errors']['cost']);
    }

    public function test_create_shipping_destination_fails_with_missing_cost(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(PosTerminal::class);
        $result = $component->instance()->createShippingDestination([
            'name' => 'Alexandria Port',
            'cost' => null,
        ]);

        $this->assertIsArray($result);
        $this->assertFalse($result['success']);
        $this->assertNull($result['data']);
        $this->assertArrayHasKey('cost', $result['errors']);
        $this->assertContains(__('pos.cost_required'), $result['errors']['cost']);
    }

    public function test_create_shipping_destination_assigns_active_pos_store_id(): void
    {
        /** @var User $companyAdmin */
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
        ]);
        $this->grantPosPermissions($companyAdmin);

        $storeB = Store::factory()->create(['company_id' => $this->company->id]);

        $this->actingAs($companyAdmin);

        Livewire::test(PosTerminal::class)
            ->call('changeStore', $storeB->id)
            ->assertRedirect(PosTerminal::getUrl());

        $component = Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $storeB->id);

        $result = $component->instance()->createShippingDestination([
            'name' => 'Store B Delivery',
            'cost' => 25.00,
        ]);

        $this->assertIsArray($result);
        $this->assertTrue($result['success']);
        $this->assertDatabaseHas('shipping_destinations', [
            'id' => $result['data']['id'],
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
            'name' => 'Store B Delivery',
        ]);
    }

    public function test_can_create_shipping_destination_inline(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(PosTerminal::class);

        $result = $component->instance()->createShippingDestination([
            'name' => 'Nasr City - Zone B',
            'cost' => 65.50,
        ]);

        $this->assertIsArray($result);
        $this->assertTrue($result['success']);
        $this->assertEquals('Nasr City - Zone B', $result['data']['name']);
        $this->assertEquals(65.50, $result['data']['cost']);
        $this->assertNull($result['message']);
        $component->assertNotified(__('pos.destination_created_successfully'));

        $this->assertDatabaseHas('shipping_destinations', [
            'id' => $result['data']['id'],
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name' => 'Nasr City - Zone B',
            'cost' => 65.50,
            'is_active' => true,
        ]);
    }

    public function test_cashier_can_create_customer_inline_from_pos(): void
    {
        $this->actingAs($this->user);

        $customerData = [
            'name' => 'Sara Connor',
            'phone' => '01012345678',
            'email' => 'sara@example.com',
            'address' => '42 Elm St.',
        ];

        $component = Livewire::test(PosTerminal::class);
        $result = $component->instance()->createCustomer($customerData);

        $this->assertIsArray($result);
        $this->assertTrue($result['success']);
        $this->assertNull($result['message']);
        $component->assertNotified(__('pos.customer_created_successfully'));
        $this->assertArrayHasKey('id', $result['data']);
        $this->assertEquals('Sara Connor', $result['data']['name']);
        $this->assertEquals('01012345678', $result['data']['phone']);
        $this->assertEquals('sara@example.com', $result['data']['email']);
        $this->assertEquals('42 Elm St.', $result['data']['address']);

        $this->assertDatabaseHas('customers', [
            'id' => $result['data']['id'],
            'company_id' => $this->company->id,
            'name' => 'Sara Connor',
            'phone' => '01012345678',
            'email' => 'sara@example.com',
            'address' => '42 Elm St.',
            'is_active' => true,
        ]);
    }

    public function test_inline_customer_creation_fails_without_required_name(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(PosTerminal::class);
        $result = $component->instance()->createCustomer([
            'name' => '',
            'phone' => '01012345678',
        ]);

        $this->assertIsArray($result);
        $this->assertFalse($result['success']);
        $this->assertNull($result['data']);
        $this->assertArrayHasKey('name', $result['errors']);
    }

    public function test_inline_customer_creation_fails_with_multiple_validation_errors(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(PosTerminal::class);
        $result = $component->instance()->createCustomer([
            'name' => '',
            'email' => 'invalid-email-address',
        ]);

        $this->assertIsArray($result);
        $this->assertFalse($result['success']);
        $this->assertNull($result['data']);
        $this->assertArrayHasKey('name', $result['errors']);
        $this->assertArrayHasKey('email', $result['errors']);
    }

    public function test_checkout_with_new_inline_created_customer_associates_invoice(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(PosTerminal::class);
        $customer = $component->instance()->createCustomer([
            'name' => 'John Wick',
            'phone' => '01099998888',
            'email' => 'john@continental.com',
            'address' => 'Continental Hotel NY',
        ]);

        $this->assertTrue($customer['success']);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 2,
            ],
        ];

        $component->call('processCheckout', $cart, [
            'customer_id' => $customer['data']['id'],
            'payment_method' => 'cash',
            'shipping_cost' => 0,
        ])
            ->assertDispatched('checkout-successful');

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals($customer['data']['id'], $invoice->customer_id);
        $this->assertEquals(40.00, (float) $invoice->total_amount);
    }

    public function test_create_shipping_destination_validates_and_handles_exceptions_via_rpc_response(): void
    {
        $this->actingAs($this->user);
        $component = Livewire::test(PosTerminal::class);
        $instance = $component->instance();

        // 1. Validation error: missing name and cost
        $invalidRes = $instance->createShippingDestination([]);
        $this->assertFalse($invalidRes['success']);
        $this->assertArrayHasKey('name', $invalidRes['errors']);
        $this->assertArrayHasKey('cost', $invalidRes['errors']);

        // 2. Success path
        $validRes = $instance->createShippingDestination([
            'name' => 'Northern Suburbs',
            'cost' => 12.5,
        ]);
        $this->assertTrue($validRes['success']);
        $this->assertEquals('Northern Suburbs', $validRes['data']['name']);
        $this->assertEquals(12.5, $validRes['data']['cost']);
        $this->assertDatabaseHas('shipping_destinations', [
            'name' => 'Northern Suburbs',
            'cost' => 12.5,
        ]);

        // Verify public component list was appended
        $destinations = $component->get('shippingDestinationList');
        $this->assertContains('Northern Suburbs', array_column($destinations, 'name'));
    }

    public function test_create_customer_validates_and_handles_exceptions_via_rpc_response(): void
    {
        $this->actingAs($this->user);
        $component = Livewire::test(PosTerminal::class);
        $instance = $component->instance();

        // 1. Validation error: missing name
        $invalidRes = $instance->createCustomer([]);
        $this->assertFalse($invalidRes['success']);
        $this->assertArrayHasKey('name', $invalidRes['errors']);

        // 2. Success path
        $validRes = $instance->createCustomer([
            'name' => 'Grace Hopper',
            'phone' => '01122334455',
        ]);
        $this->assertTrue($validRes['success']);
        $this->assertEquals('Grace Hopper', $validRes['data']['name']);
        $this->assertDatabaseHas('customers', [
            'name' => 'Grace Hopper',
            'phone' => '01122334455',
        ]);

        // Verify public component list was appended
        $customers = $component->get('customerList');
        $this->assertContains('Grace Hopper', array_column($customers, 'name'));
    }

    public function test_change_store_handles_unauthorized_and_invalid_stores_gracefully(): void
    {
        $this->actingAs($this->user);

        // Store-level user cannot change store
        $otherStore = Store::factory()->create(['company_id' => $this->company->id]);
        $component = Livewire::test(PosTerminal::class)
            ->call('changeStore', $otherStore->id);

        // Store ID must remain unchanged for store-level user
        $this->assertEquals($this->store->id, $component->get('storeId'));

        // Admin (company-level) user attempting to switch to non-existent store
        $admin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null, // Company-level
        ]);
        $this->grantPosPermissions($admin);
        $this->actingAs($admin);

        Livewire::test(PosTerminal::class)
            ->call('changeStore', 999999); // Non-existent store ID completes without 500 error
    }

    public function test_get_extra_item_presets_handles_exception_gracefully(): void
    {
        $this->actingAs($this->user);

        try {
            InvoiceExtraItemPreset::addGlobalScope('simulate_failure', function () {
                throw new \RuntimeException('Simulated query failure');
            });

            $component = Livewire::test(PosTerminal::class);
            $component->call('getExtraItemPresets')
                ->assertNotified(__('pos.extra_item_presets_load_failed'));

            $this->assertSame([], $component->instance()->getExtraItemPresets());
        } finally {
            $reflection = new \ReflectionClass(InvoiceExtraItemPreset::class);
            $property = $reflection->getProperty('globalScopes');
            $scopes = $property->getValue();
            unset($scopes[InvoiceExtraItemPreset::class]['simulate_failure']);
            $property->setValue(null, $scopes);
        }
    }
}
