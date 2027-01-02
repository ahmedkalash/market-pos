<?php

namespace Tests\Feature;

use App\DTOs\Checkout\CartItemDTO;
use App\DTOs\Checkout\CheckoutMetaDataDTO;
use App\Enums\MovementType;
use App\Enums\PaymentMethod;
use App\Enums\SaleInvoiceStatus;
use App\Exceptions\DraftInvoiceUnavailableException;
use App\Filament\Pages\PosTerminal;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Models\User;
use App\Services\PosCheckoutService;
use Filament\Notifications\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

class PosTerminalHeldCartsTest extends PosTerminalTestCase
{
    public function test_hold_cart_saves_draft_invoice(): void
    {
        $this->actingAs($this->user);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 2,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('cart-held-successful');

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals(SaleInvoiceStatus::Draft, $invoice->status);

        // Verify stock is NOT deducted on draft hold
        $this->variant->refresh();
        $this->assertEquals(50.0, (float) $this->variant->quantity);
    }

    public function test_hold_cart_persists_selected_payment_method_and_null_discount_when_not_provided(): void
    {
        $this->actingAs($this->user);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'price_type' => 'retail',
                'qty' => 2,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'payment_method' => 'card',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('cart-held-successful');

        $invoice = SaleInvoice::latest('id')->first();
        $this->assertNotNull($invoice);
        $this->assertSame(SaleInvoiceStatus::Draft, $invoice->status);
        $this->assertSame($this->company->id, $invoice->company_id);
        $this->assertSame($this->store->id, $invoice->store_id);
        $this->assertSame(PaymentMethod::Card, $invoice->payment_method);
        $this->assertNull($invoice->discount_type);
        $this->assertNull($invoice->discount_amount);
    }

    public function test_hold_cart_creates_draft_invoice_with_translated_pos_notes(): void
    {
        $this->actingAs($this->user);

        app()->setLocale('en');

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 1,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('cart-held-successful');

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals(SaleInvoiceStatus::Draft, $invoice->status);
        $this->assertEquals('Created via POS Terminal', $invoice->notes);
        $this->assertEquals(__('pos.created_via_terminal'), $invoice->notes);
    }

    public function test_hold_cart_dispatches_cart_held_successful_event_with_invoice_number_and_total(): void
    {
        $this->actingAs($this->user);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 3, // 3 * 20.00 = 60.00
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('cart-held-successful', function (string $eventName, array $params): bool {
                $payload = is_array($params[0] ?? null) ? $params[0] : $params;

                return ! empty($payload['invoice_number']) && (float) $payload['total'] === 60.0;
            })
            ->assertNotified();

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertSame(SaleInvoiceStatus::Draft, $invoice->status);
        $this->assertSame(60.0, (float) $invoice->total_amount);
    }

    public function test_hold_cart_with_customer_shipping_and_extra_items_persists_all_draft_relations(): void
    {
        $this->actingAs($this->user);

        $customer = Customer::factory()->create([
            'company_id' => $this->company->id,
            'is_active' => true,
        ]);

        $destination = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name' => 'Express Courier',
            'cost' => 15.00,
        ]);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 2, // 2 * 20 = 40.00
                'discount_type' => 'fixed',
                'discount_amount' => 2.00, // 2 * 2 = 4.00 discount => 36.00
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'customer_id' => $customer->id,
                'payment_method' => 'cash',
                'global_discount_type' => 'fixed',
                'global_discount_amount' => 6.00, // 36 - 6 = 30.00
                'shipping_destination_id' => $destination->id,
                'shipping_cost' => 15.00, // 30 + 15 = 45.00
                'shipping_address' => '123 Main St, Nasr City',
                'extra_items' => [
                    [
                        'name' => 'Packaging Service',
                        'action_type' => 'addition',
                        'amount' => 10.00,
                    ],
                    [
                        'name' => 'Promo Voucher',
                        'action_type' => 'subtraction',
                        'amount' => 5.00,
                    ],
                ],
            ])
            ->assertDispatched('cart-held-successful');

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertSame(SaleInvoiceStatus::Draft, $invoice->status);
        $this->assertSame($customer->id, $invoice->customer_id);
        $this->assertSame($destination->id, $invoice->shipping_destination_id);
        $this->assertSame(15.0, (float) $invoice->shipping_cost);
        $this->assertSame('123 Main St, Nasr City', $invoice->shipping_address);
        $this->assertSame(40.0, (float) $invoice->subtotal);
        $this->assertSame(6.0, (float) $invoice->global_discount_amount);
        $this->assertSame(5.0, (float) $invoice->extra_items_total);
        $this->assertSame(50.0, (float) $invoice->total_amount); // 30 (items post discount) + 5 (net extras) + 15 (shipping) = 50.00
        $this->assertCount(1, $invoice->items);
        $this->assertCount(2, $invoice->extraItems);

        // Assert stock remains completely untouched on hold
        $this->variant->refresh();
        $this->assertSame(50.0, (float) $this->variant->quantity);
    }

    public function test_hold_cart_does_not_deduct_inventory_stock_or_create_inventory_movements(): void
    {
        $this->actingAs($this->user);

        $initialStock = (float) $this->variant->quantity;

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 10,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('cart-held-successful');

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertSame(SaleInvoiceStatus::Draft, $invoice->status);

        // Verify stock is identical
        $this->variant->refresh();
        $this->assertSame($initialStock, (float) $this->variant->quantity);

        // Verify NO inventory movement was logged
        $movementsCount = InventoryMovement::where('reference_type', SaleInvoice::class)
            ->where('reference_id', $invoice->id)
            ->count();
        $this->assertSame(0, $movementsCount);
    }

    public function test_hold_cart_dispatches_event_with_invoice_id(): void
    {
        $this->actingAs($this->user);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 2,
            ],
        ];

        $component = Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('cart-held-successful');

        $invoice = SaleInvoice::where('store_id', $this->store->id)
            ->where('status', SaleInvoiceStatus::Draft)
            ->latest()
            ->first();
        $this->assertNotNull($invoice);

        $dispatch = collect(data_get($component->effects, 'dispatches'))->firstWhere('name', 'cart-held-successful');
        $this->assertNotNull($dispatch);
        $payload = $dispatch['params'][0] ?? $dispatch['params'];
        $this->assertEquals($invoice->id, $payload['invoice_id']);
        $this->assertEquals($invoice->invoice_number, $payload['invoice_number']);
    }

    public function test_cashier_can_hold_cart_with_custom_reference_tag(): void
    {
        $this->actingAs($this->user);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 3,
                'discount_amount' => 2.0,
                'discount_type' => 'fixed',
            ],
        ];

        $component = Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'payment_method' => 'cash',
                'hold_reference' => 'Table 14 - Red Car',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('cart-held-successful');

        $this->assertDatabaseHas('sale_invoices', [
            'store_id' => $this->store->id,
            'hold_reference' => 'Table 14 - Red Car',
            'status' => SaleInvoiceStatus::Draft->value,
        ]);

        $this->assertEquals(1, $component->get('heldCartsCount'));

        $dispatch = collect(data_get($component->effects, 'dispatches'))->firstWhere('name', 'cart-held-successful');
        $this->assertNotNull($dispatch);
        $payload = $dispatch['params'][0] ?? $dispatch['params'];
        $this->assertEquals('Table 14 - Red Car', $payload['hold_reference']);
    }

    public function test_hold_cart_supports_max_255_character_hold_reference_and_rejects_exceeding_length(): void
    {
        $this->actingAs($this->user);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 1,
            ],
        ];

        // 1. Exactly 255 characters should pass and be stored accurately
        $longReference255 = str_repeat('A', 255);

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'payment_method' => 'cash',
                'hold_reference' => $longReference255,
                'shipping_cost' => 0,
            ])
            ->assertDispatched('cart-held-successful');

        $this->assertDatabaseHas('sale_invoices', [
            'store_id' => $this->store->id,
            'hold_reference' => $longReference255,
            'status' => SaleInvoiceStatus::Draft->value,
        ]);

        // 2. 256 characters should fail validation, notify user, and return cleanly without throwing Halt
        $tooLongReference256 = str_repeat('B', 256);

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'payment_method' => 'cash',
                'hold_reference' => $tooLongReference256,
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('cart-held-successful');

        $this->assertDatabaseMissing('sale_invoices', [
            'hold_reference' => $tooLongReference256,
        ]);
    }

    public function test_get_held_invoices_returns_only_active_store_drafts(): void
    {
        $this->actingAs($this->user);

        // Create 2 draft invoices in current store
        $customer = Customer::factory()->create([
            'company_id' => $this->company->id,
            'name' => 'John Doe',
            'phone' => '1234567890',
        ]);

        $cart1 = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 2,
            ],
        ];
        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart1, [
                'payment_method' => 'cash',
                'hold_reference' => 'Order A',
                'customer_id' => $customer->id,
                'shipping_cost' => 0,
            ]);

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart1, [
                'payment_method' => 'card',
                'hold_reference' => 'Order B',
                'shipping_cost' => 0,
            ]);

        // Create 1 draft invoice in a DIFFERENT store
        $otherStore = Store::factory()->create(['company_id' => $this->company->id]);
        $otherUser = User::factory()->create(['company_id' => $this->company->id, 'store_id' => $otherStore->id]);
        $otherProduct = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $otherStore->id,
            'category_id' => $this->variant->product->category_id,
            'tax_class_id' => $this->variant->product->tax_class_id,
        ]);
        $otherVariant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $otherStore->id,
            'product_id' => $otherProduct->id,
            'uom_id' => $this->variant->uom_id,
        ]);
        $this->actingAs($otherUser);
        PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $otherVariant->id, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $otherStore->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Other Store Draft',
            ]),
            $otherUser->id
        );
        $this->actingAs($this->user);

        $component = Livewire::test(PosTerminal::class);
        $response = $component->instance()->getHeldInvoices();

        $this->assertTrue($response['success']);
        $this->assertCount(2, $response['data']);

        $references = array_column($response['data'], 'hold_reference');
        $this->assertContains('Order A', $references);
        $this->assertContains('Order B', $references);
        $this->assertNotContains('Other Store Draft', $references);

        // Verify structure of preview fields
        $first = $response['data'][0];
        $this->assertArrayHasKey('id', $first);
        $this->assertArrayHasKey('invoice_number', $first);
        $this->assertArrayHasKey('hold_reference', $first);
        $this->assertArrayHasKey('customer_name', $first);
        $this->assertArrayHasKey('items_count', $first);
        $this->assertArrayHasKey('items_preview', $first);
        $this->assertArrayHasKey('total_amount', $first);
        $this->assertArrayHasKey('created_at_human', $first);
        $this->assertArrayHasKey('cashier_name', $first);
    }

    public function test_get_held_invoices_filters_by_search_query_across_reference_customer_phone_and_invoice_number(): void
    {
        $this->actingAs($this->user);

        $customer1 = Customer::factory()->create([
            'company_id' => $this->company->id,
            'name' => 'Ahmed Alpha',
            'phone' => '01011112222',
        ]);

        $customer2 = Customer::factory()->create([
            'company_id' => $this->company->id,
            'name' => 'Sara Beta',
            'phone' => '01233334444',
        ]);

        $cartItem = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 1,
            ],
        ];

        // 1. Hold cart with reference and customer 1
        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cartItem, [
                'payment_method' => 'cash',
                'hold_reference' => 'VIP Table 7',
                'customer_id' => $customer1->id,
                'shipping_cost' => 0,
            ]);

        // 2. Hold cart with reference and customer 2
        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cartItem, [
                'payment_method' => 'card',
                'hold_reference' => 'Drive Thru 3',
                'customer_id' => $customer2->id,
                'shipping_cost' => 0,
            ]);

        // 3. Hold cart with reference and walk-in customer (no customer_id)
        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cartItem, [
                'payment_method' => 'cash',
                'hold_reference' => 'Takeaway Express',
                'shipping_cost' => 0,
            ]);

        $component = Livewire::test(PosTerminal::class);
        $instance = $component->instance();

        // Total held carts count is 3
        $this->assertEquals(3, $component->get('heldCartsCount'));

        // Case A: Search by hold reference ("VIP")
        $resA = $instance->getHeldInvoices('VIP');
        $this->assertTrue($resA['success']);
        $this->assertCount(1, $resA['data']);
        $this->assertEquals('VIP Table 7', $resA['data'][0]['hold_reference']);
        $this->assertEquals('Ahmed Alpha', $resA['data'][0]['customer_name']);

        // Case B: Search by customer name ("Sara")
        $resB = $instance->getHeldInvoices('Sara');
        $this->assertTrue($resB['success']);
        $this->assertCount(1, $resB['data']);
        $this->assertEquals('Drive Thru 3', $resB['data'][0]['hold_reference']);
        $this->assertEquals('Sara Beta', $resB['data'][0]['customer_name']);

        // Case C: Search by customer phone ("0101111")
        $resC = $instance->getHeldInvoices('0101111');
        $this->assertTrue($resC['success']);
        $this->assertCount(1, $resC['data']);
        $this->assertEquals('VIP Table 7', $resC['data'][0]['hold_reference']);

        // Case D: Search by invoice number
        $takeawayDraft = SaleInvoice::where('hold_reference', 'Takeaway Express')->first();
        $this->assertNotNull($takeawayDraft);
        $resD = $instance->getHeldInvoices($takeawayDraft->invoice_number);
        $this->assertTrue($resD['success']);
        $this->assertCount(1, $resD['data']);
        $this->assertEquals('Takeaway Express', $resD['data'][0]['hold_reference']);

        // Case E: Search with non-matching string
        $resE = $instance->getHeldInvoices('NonExistentQueryXYZ');
        $this->assertTrue($resE['success']);
        $this->assertCount(0, $resE['data']);

        // Assert search does NOT overwrite heldCartsCount badge
        $this->assertEquals(3, $component->get('heldCartsCount'));

        // Case F: Blank/null search returns all store drafts
        $resF = $instance->getHeldInvoices(null);
        $this->assertTrue($resF['success']);
        $this->assertCount(3, $resF['data']);
    }

    public function test_fetch_draft_invoice_rehydrates_complete_cart_data_accurately(): void
    {
        $this->actingAs($this->user);

        $customer = Customer::factory()->create([
            'company_id' => $this->company->id,
            'name' => 'Jane Smith',
        ]);

        $destination = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name' => 'Downtown Express',
            'cost' => 15.00,
        ]);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 4,
                'discount_amount' => 5.0,
                'discount_type' => 'fixed',
            ],
        ];

        $extraItems = [
            [
                'name' => 'Gift Wrap',
                'amount' => 3.50,
                'action_type' => 'addition',
                'notes' => 'Blue Ribbon',
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'payment_method' => 'card',
                'hold_reference' => 'VIP Table',
                'customer_id' => $customer->id,
                'global_discount_type' => 'fixed',
                'global_discount_amount' => 10.0,
                'shipping_destination_id' => $destination->id,
                'shipping_cost' => 15.0,
                'shipping_address' => '123 Main St, Apt 4B',
                'extra_items' => $extraItems,
            ]);

        $invoice = SaleInvoice::where('store_id', $this->store->id)->draft()->first();
        $this->assertNotNull($invoice);

        $component = Livewire::test(PosTerminal::class);
        $response = $component->instance()->fetchDraftInvoice($invoice->id);

        $this->assertTrue($response['success']);
        $data = $response['data'];

        $this->assertEquals($invoice->id, $data['id']);
        $this->assertEquals($invoice->invoice_number, $data['invoice_number']);
        $this->assertEquals('VIP Table', $data['hold_reference']);
        $this->assertEquals($customer->id, $data['customer_id']);
        $this->assertEquals('Jane Smith', $data['customer_name']);
        $this->assertEquals('card', $data['payment_method']);
        $this->assertEquals('fixed', $data['global_discount_type']);
        $this->assertEquals(10.0, $data['global_discount_amount']);
        $this->assertEquals($destination->id, $data['shipping_destination_id']);
        $this->assertEquals(15.0, $data['shipping_cost']);
        $this->assertEquals('123 Main St, Apt 4B', $data['shipping_address']);
        $this->assertFalse($data['has_stock_warning']);

        $this->assertCount(1, $data['extra_items']);
        $this->assertEquals('Gift Wrap', $data['extra_items'][0]['name']);
        $this->assertEquals(3.5, $data['extra_items'][0]['amount']);
        $this->assertEquals('addition', $data['extra_items'][0]['action_type']);

        $this->assertCount(1, $data['cart_items']);
        $item = $data['cart_items'][0];
        $this->assertEquals($this->variant->id, $item['variant_id']);
        $this->assertEquals(4.0, $item['qty']);
        $this->assertEquals('retail', $item['priceType']);
        $this->assertEquals('fixed', $item['discountType']);
        $this->assertEquals(5.0, $item['discountAmount']);
        $this->assertFalse($item['stock_warning']);
    }

    public function test_fetch_draft_invoice_flags_stock_warning_when_variant_stock_is_insufficient(): void
    {
        $this->actingAs($this->user);

        // Create variant with stock = 10
        $lowStockVariant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'uom_id' => $this->variant->uom_id,
        ]);

        // Hold cart requesting 5 units (valid when held)
        $invoice = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $lowStockVariant->id, 'qty' => 5, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Stock Test',
            ]),
            $this->user->id
        );

        // Later, physical stock drops to 2 (e.g. sold elsewhere)
        $lowStockVariant->update(['quantity' => 2]);

        $component = Livewire::test(PosTerminal::class);
        $response = $component->instance()->fetchDraftInvoice($invoice->id);

        $this->assertTrue($response['success']);
        $data = $response['data'];

        $this->assertTrue($data['has_stock_warning']);
        $this->assertCount(1, $data['cart_items']);
        $this->assertTrue($data['cart_items'][0]['stock_warning']);
        $this->assertEquals(2.0, $data['cart_items'][0]['stock']);
        $this->assertEquals(5.0, $data['cart_items'][0]['qty']);
    }

    public function test_checkout_resumed_draft_finalizes_in_place_without_duplicate_invoice(): void
    {
        $this->actingAs($this->user);

        // 1. Initial hold
        $cartInitial = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 2,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cartInitial, [
                'payment_method' => 'cash',
                'hold_reference' => 'Table Resumed',
                'shipping_cost' => 0,
            ]);

        $initialDraft = SaleInvoice::where('store_id', $this->store->id)->draft()->first();
        $this->assertNotNull($initialDraft);
        $draftId = $initialDraft->id;
        $draftNumber = $initialDraft->invoice_number;

        $this->assertEquals(1, SaleInvoice::count());

        // 2. Checkout resumed draft with updated quantity (3 units) and draft_invoice_id
        $cartUpdated = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 3,
            ],
        ];

        $component = Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cartUpdated, [
                'payment_method' => 'cash',
                'draft_invoice_id' => $draftId,
                'hold_reference' => 'Table Resumed',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('checkout-successful');

        // Verify NO duplicate invoice was created!
        $this->assertEquals(1, SaleInvoice::count());

        // Verify the existing invoice was finalized in-place
        $finalizedInvoice = SaleInvoice::find($draftId);
        $this->assertNotNull($finalizedInvoice);
        $this->assertEquals($draftNumber, $finalizedInvoice->invoice_number);
        $this->assertEquals(SaleInvoiceStatus::Finalized, $finalizedInvoice->status);
        $this->assertEquals(3 * 20.00, (float) $finalizedInvoice->total_amount);

        // Verify inventory movements occurred for the finalized items
        $this->assertDatabaseHas('inventory_movements', [
            'store_id' => $this->store->id,
            'variant_id' => $this->variant->id,
            'type' => MovementType::Sale->value,
        ]);
        $this->assertEquals(47.0, (float) $this->variant->fresh()->quantity);

        // Verify heldCartsCount is now 0
        $this->assertEquals(0, $component->get('heldCartsCount'));
    }

    public function test_reholding_resumed_draft_updates_draft_in_place_without_duplicate_invoice(): void
    {
        $this->actingAs($this->user);

        // 1. Initial hold
        $cartInitial = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 1,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cartInitial, [
                'payment_method' => 'cash',
                'hold_reference' => 'Table Old Note',
                'shipping_cost' => 0,
            ]);

        $initialDraft = SaleInvoice::where('store_id', $this->store->id)->draft()->first();
        $draftId = $initialDraft->id;

        $this->assertEquals(1, SaleInvoice::count());

        // 2. Re-hold with draft_invoice_id, updated reference, and updated qty
        $cartUpdated = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 4,
            ],
        ];

        $component = Livewire::test(PosTerminal::class)
            ->call('holdCart', $cartUpdated, [
                'payment_method' => 'cash',
                'draft_invoice_id' => $draftId,
                'hold_reference' => 'Table New Note',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('cart-held-successful');

        // Verify NO duplicate invoice was created
        $this->assertEquals(1, SaleInvoice::count());

        $updatedDraft = SaleInvoice::find($draftId);
        $this->assertEquals(SaleInvoiceStatus::Draft, $updatedDraft->status);
        $this->assertEquals('Table New Note', $updatedDraft->hold_reference);
        $this->assertEquals(1, $updatedDraft->items()->count());
        $this->assertEquals(4.0, (float) $updatedDraft->items()->first()->quantity);

        $this->assertEquals(1, $component->get('heldCartsCount'));
    }

    public function test_discard_draft_invoice_deletes_record_and_cascades_relations(): void
    {
        $this->actingAs($this->user);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 2,
            ],
        ];

        $extraItems = [
            [
                'name' => 'Packing Box',
                'amount' => 5.0,
                'action_type' => 'addition',
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'payment_method' => 'cash',
                'hold_reference' => 'To Discard',
                'extra_items' => $extraItems,
                'shipping_cost' => 0,
            ]);

        $invoice = SaleInvoice::where('store_id', $this->store->id)->draft()->first();
        $this->assertNotNull($invoice);
        $invoiceId = $invoice->id;

        $component = Livewire::test(PosTerminal::class);
        $this->assertEquals(1, $component->get('heldCartsCount'));

        $response = $component->instance()->discardDraftInvoice($invoiceId);

        $this->assertTrue($response['success']);
        $this->assertDatabaseMissing('sale_invoices', ['id' => $invoiceId]);
        $this->assertDatabaseMissing('sale_invoice_items', ['sale_invoice_id' => $invoiceId]);
        $this->assertDatabaseMissing('sale_invoice_extra_items', ['sale_invoice_id' => $invoiceId]);

        $this->assertEquals(0, $component->get('heldCartsCount'));
    }

    public function test_cannot_fetch_or_discard_draft_invoice_from_another_store(): void
    {
        $this->actingAs($this->user);

        $otherStore = Store::factory()->create(['company_id' => $this->company->id]);
        $otherUser = User::factory()->create(['company_id' => $this->company->id, 'store_id' => $otherStore->id]);
        $otherProduct = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $otherStore->id,
            'category_id' => $this->variant->product->category_id,
            'tax_class_id' => $this->variant->product->tax_class_id,
        ]);
        $otherVariant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $otherStore->id,
            'product_id' => $otherProduct->id,
            'uom_id' => $this->variant->uom_id,
        ]);

        $this->actingAs($otherUser);
        $otherInvoice = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $otherVariant->id, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $otherStore->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Protected Store B',
            ]),
            $otherUser->id
        );
        $this->actingAs($this->user);

        $component = Livewire::test(PosTerminal::class);

        // Attempt to fetch other store's draft
        $fetchResponse = $component->instance()->fetchDraftInvoice($otherInvoice->id);
        $this->assertFalse($fetchResponse['success']);

        // Attempt to discard other store's draft
        $discardResponse = $component->instance()->discardDraftInvoice($otherInvoice->id);
        $this->assertFalse($discardResponse['success']);

        // Assert record is untouched
        $this->assertDatabaseHas('sale_invoices', ['id' => $otherInvoice->id]);
    }

    public function test_thermal_receipt_print_route_displays_hold_reference_and_draft_disclaimer(): void
    {
        Permission::firstOrCreate(['name' => 'view_sale_invoice', 'guard_name' => 'web']);
        setPermissionsTeamId($this->company->id);
        $this->user->givePermissionTo('view_sale_invoice');

        $this->actingAs($this->user);

        $invoice = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variant->id, 'qty' => 2, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Table VIP 99',
            ]),
            $this->user->id
        );

        $response = $this->get("/print/invoice/sale_invoice/{$invoice->id}");

        $response->assertOk();
        $response->assertSee('Table VIP 99');
        $response->assertSee(__('app.draft_invoice_disclaimer'));
    }

    public function test_fetch_draft_invoice_handles_exception_gracefully(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(PosTerminal::class);
        $result = $component->call('fetchDraftInvoice', 999999);

        $result->assertNotified(__('pos.draft_resume_failed'));
        $response = $result->instance()->fetchDraftInvoice(999999);
        $this->assertFalse($response['success']);
        $this->assertNotNull($response['message']);
    }

    public function test_discard_draft_invoice_handles_exception_gracefully(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(PosTerminal::class);
        $result = $component->call('discardDraftInvoice', 999999);

        $result->assertNotified(__('pos.draft_discard_failed'));
        $response = $result->instance()->discardDraftInvoice(999999);
        $this->assertFalse($response['success']);
        $this->assertNotNull($response['message']);
    }

    public function test_get_held_invoices_handles_missing_store_with_danger_notification(): void
    {
        Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);

        $admin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null, // Company-level, no store selected initially
        ]);
        $this->grantPosPermissions($admin);
        $this->actingAs($admin);

        $component = Livewire::test(PosTerminal::class);
        $result = $component->call('getHeldInvoices');

        $result->assertNotified(__('pos.select_store_first'));
        $response = $result->instance()->getHeldInvoices();
        $this->assertFalse($response['success']);
    }

    public function test_draft_rehydration_payload_includes_barcodes_and_image(): void
    {
        $this->actingAs($this->user);

        ProductBarcode::create([
            'product_variant_id' => $this->variant->id,
            'barcode' => 'BAR-CODE-998877',
        ]);

        $invoice = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variant->id, 'qty' => 3, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Schema Contract Test',
            ]),
            $this->user->id
        );

        $component = Livewire::test(PosTerminal::class);
        $response = $component->instance()->fetchDraftInvoice($invoice->id);

        $this->assertTrue($response['success']);
        $this->assertNotEmpty($response['data']['cart_items']);

        $item = $response['data']['cart_items'][0];
        $this->assertArrayHasKey('variant_id', $item);
        $this->assertArrayHasKey('product_id', $item);
        $this->assertArrayHasKey('category_id', $item);
        $this->assertArrayHasKey('name', $item);
        $this->assertArrayHasKey('barcodes', $item);
        $this->assertArrayHasKey('image', $item);
        $this->assertArrayHasKey('retail_price', $item);
        $this->assertArrayHasKey('wholesale_price', $item);
        $this->assertArrayHasKey('stock', $item);
        $this->assertArrayHasKey('qty', $item);
        $this->assertArrayHasKey('priceType', $item);
        $this->assertArrayHasKey('discountType', $item);
        $this->assertArrayHasKey('discountAmount', $item);
        $this->assertArrayHasKey('stock_warning', $item);

        $this->assertIsArray($item['barcodes']);
        $this->assertContains('BAR-CODE-998877', $item['barcodes']);
        $this->assertEquals(3.0, $item['qty']);
    }

    public function test_checkout_with_deleted_draft_invoice_id_returns_graceful_error(): void
    {
        $this->actingAs($this->user);

        $invoice = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variant->id, 'qty' => 2, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Concurrent Cashier Test',
            ]),
            $this->user->id
        );

        $draftId = $invoice->id;

        // Simulate another cashier discarding/deleting the draft
        $invoice->delete();

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 2,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'draft_invoice_id' => $draftId,
                'shipping_cost' => 0,
            ])
            ->assertNotified(__('pos.checkout_failed'))
            ->assertNotDispatched('checkout-successful');

        $this->assertDatabaseMissing('sale_invoices', [
            'id' => $draftId,
            'status' => SaleInvoiceStatus::Finalized->value,
        ]);
    }

    public function test_rehold_with_deleted_draft_invoice_id_returns_graceful_error(): void
    {
        $this->actingAs($this->user);

        $invoice = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variant->id, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Concurrent Hold Test',
            ]),
            $this->user->id
        );

        $draftId = $invoice->id;
        $invoice->delete();

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 3,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'payment_method' => 'cash',
                'draft_invoice_id' => $draftId,
                'shipping_cost' => 0,
            ])
            ->assertNotified(__('pos.cart_hold_failed'))
            ->assertNotDispatched('cart-held-successful');
    }

    public function test_checkout_with_already_finalized_draft_invoice_returns_draft_unavailable_error(): void
    {
        $this->actingAs($this->user);

        $invoice = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variant->id, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Already Finalized Test',
            ]),
            $this->user->id
        );

        // Simulate another cashier finalizing the draft (row still exists, but status is Finalized)
        $invoice->update(['status' => SaleInvoiceStatus::Finalized]);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 1,
            ],
        ];

        // Passes exists:sale_invoices,id validation, but PosCheckoutService rejects it via DraftInvoiceUnavailableException
        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'draft_invoice_id' => $invoice->id,
                'shipping_cost' => 0,
            ])
            ->assertNotified(__('pos.draft_already_settled'))
            ->assertNotDispatched('draft-unlinked')
            ->assertNotDispatched('checkout-successful');
    }

    public function test_checkout_with_draft_from_different_store_is_rejected(): void
    {
        $this->actingAs($this->user);

        $storeB = Store::factory()->create(['company_id' => $this->company->id]);
        $variantB = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
            'product_id' => $this->variant->product_id,
            'uom_id' => $this->variant->uom_id,
            'retail_price' => 25.00,
        ]);

        // Hold a draft in Store A
        $draftStoreA = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variant->id, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Store A Draft',
            ]),
            $this->user->id
        );

        // Cashier user assigned to Store B
        $userStoreB = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
        ]);
        $this->grantPosPermissions($userStoreB);
        $this->actingAs($userStoreB);

        $cartB = [
            [
                'variant_id' => $variantB->id,
                'name' => $variantB->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 1,
            ],
        ];

        // Attempting to checkout in Store B with Store A's draft ID
        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cartB, [
                'payment_method' => 'cash',
                'draft_invoice_id' => $draftStoreA->id,
                'shipping_cost' => 0,
            ])
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('pos.checkout_failed'))
                    ->body(__('pos.draft_not_found'))
            )
            ->assertNotDispatched('draft-unlinked')
            ->assertNotDispatched('checkout-successful');

        // Verify Store A's draft is untouched and still Draft
        $this->assertDatabaseHas('sale_invoices', [
            'id' => $draftStoreA->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft->value,
        ]);
    }

    public function test_rehold_with_draft_from_different_store_is_rejected(): void
    {
        $this->actingAs($this->user);

        $storeB = Store::factory()->create(['company_id' => $this->company->id]);
        $variantB = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
            'product_id' => $this->variant->product_id,
            'uom_id' => $this->variant->uom_id,
        ]);

        $draftStoreA = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variant->id, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Store A Isolation Test',
            ]),
            $this->user->id
        );

        $userStoreB = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
        ]);
        $this->grantPosPermissions($userStoreB);
        $this->actingAs($userStoreB);

        $cartB = [
            [
                'variant_id' => $variantB->id,
                'name' => $variantB->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 2,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cartB, [
                'payment_method' => 'cash',
                'draft_invoice_id' => $draftStoreA->id,
                'shipping_cost' => 0,
            ])
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('pos.cart_hold_failed'))
                    ->body(__('pos.draft_not_found'))
            )
            ->assertNotDispatched('draft-unlinked')
            ->assertNotDispatched('cart-held-successful');

        $this->assertDatabaseHas('sale_invoices', [
            'id' => $draftStoreA->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft->value,
        ]);
    }

    public function test_consecutive_checkout_attempts_on_settled_draft_remain_blocked_without_duplicate_sale(): void
    {
        $this->actingAs($this->user);

        $invoice = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variant->id, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Collision Block Test',
            ]),
            $this->user->id
        );

        // Finalize by another cashier
        PosCheckoutService::make()->checkout(
            [CartItemDTO::fromArray(['variant_id' => $this->variant->id, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'draft_invoice_id' => $invoice->id,
            ]),
            $this->user->id
        );

        $this->assertEquals(49.0, (float) $this->variant->fresh()->quantity);
        $this->assertEquals(1, SaleInvoice::where('company_id', $this->company->id)->count());

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 1,
            ],
        ];

        $component = Livewire::test(PosTerminal::class);

        // First attempt by cashier who still had draft loaded
        $component->call('processCheckout', $cart, [
            'payment_method' => 'cash',
            'draft_invoice_id' => $invoice->id,
            'shipping_cost' => 0,
        ])
            ->assertNotified(__('pos.draft_already_settled'))
            ->assertNotDispatched('draft-unlinked')
            ->assertNotDispatched('checkout-successful');

        // Second consecutive attempt (e.g. cashier double-clicks or tries again)
        $component->call('processCheckout', $cart, [
            'payment_method' => 'cash',
            'draft_invoice_id' => $invoice->id,
            'shipping_cost' => 0,
        ])
            ->assertNotified(__('pos.draft_already_settled'))
            ->assertNotDispatched('draft-unlinked')
            ->assertNotDispatched('checkout-successful');

        // Confirm zero duplicate invoices were created and stock was not double-deducted
        $this->assertEquals(1, SaleInvoice::where('company_id', $this->company->id)->count());
        $this->assertEquals(49.0, (float) $this->variant->fresh()->quantity);

        // Now cashier intentionally unlinks to create a separate new sale
        $component->call('processCheckout', $cart, [
            'payment_method' => 'cash',
            'draft_invoice_id' => null,
            'shipping_cost' => 0,
        ])
            ->assertDispatched('checkout-successful');

        $this->assertEquals(2, SaleInvoice::where('company_id', $this->company->id)->count());
        $this->assertEquals(48.0, (float) $this->variant->fresh()->quantity);
    }

    public function test_rehydrated_draft_uses_current_variant_price_not_held_price(): void
    {
        $this->actingAs($this->user);

        // 1. Initial price is 20.00
        $this->assertEquals(20.00, (float) $this->variant->retail_price);

        $invoice = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variant->id, 'qty' => 2, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Dynamic Price Verification',
            ]),
            $this->user->id
        );

        // 2. Retail price is updated to 35.00
        $this->variant->update(['retail_price' => 35.00]);

        $component = Livewire::test(PosTerminal::class);
        $response = $component->instance()->fetchDraftInvoice($invoice->id);

        $this->assertTrue($response['success']);
        $item = $response['data']['cart_items'][0];

        // 3. Dynamic price reflects current 35.00, NOT the old held price 20.00
        $this->assertEquals(35.00, (float) $item['retail_price']);
    }

    public function test_hold_and_resume_draft_atomically_holds_current_cart_and_returns_resumed_draft(): void
    {
        $this->actingAs($this->user);

        $customer = Customer::factory()->create(['company_id' => $this->company->id]);

        // 1. Create an existing held draft (Draft B)
        $draftB = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variant->id, 'qty' => 5, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'customer_id' => $customer->id,
                'payment_method' => 'card',
                'hold_reference' => 'Draft B Waiting For Resumption',
            ]),
            $this->user->id
        );

        $this->assertEquals(1, SaleInvoice::where('store_id', $this->store->id)->draft()->count());

        // 2. Active cart in POS (Draft A) to be held
        $cartA = [
            [
                'variant_id' => $this->variant->id,
                'qty' => 2,
                'price_type' => 'retail',
            ],
        ];

        $metaA = [
            'store_id' => $this->store->id,
            'company_id' => $this->company->id,
            'customer_id' => $customer->id,
            'payment_method' => 'cash',
            'hold_reference' => 'Active Cart Newly Held',
        ];

        $component = Livewire::test(PosTerminal::class);
        $response = $component->instance()->holdAndResumeDraft($cartA, $metaA, $draftB->id);

        $this->assertTrue($response['success']);
        $this->assertNotNull($response['data']['held_invoice_id']);
        $this->assertDatabaseHas('sale_invoices', [
            'id' => $response['data']['held_invoice_id'],
            'status' => SaleInvoiceStatus::Draft->value,
            'hold_reference' => 'Active Cart Newly Held',
        ]);
        $this->assertEquals($draftB->id, $response['data']['resumed_draft']['id']);
        $this->assertEquals('Draft B Waiting For Resumption', $response['data']['resumed_draft']['hold_reference']);
        $this->assertEquals(5.0, (float) $response['data']['resumed_draft']['cart_items'][0]['qty']);

        // 3. Database should now contain 2 draft invoices
        $this->assertEquals(2, SaleInvoice::where('store_id', $this->store->id)->draft()->count());
        $this->assertEquals(2, $component->get('heldCartsCount'));
    }

    public function test_hold_and_resume_draft_fails_gracefully_when_resume_target_is_not_found(): void
    {
        $this->actingAs($this->user);

        $cartA = [
            [
                'variant_id' => $this->variant->id,
                'qty' => 2,
                'price_type' => 'retail',
            ],
        ];

        $metaA = [
            'store_id' => $this->store->id,
            'company_id' => $this->company->id,
            'payment_method' => 'cash',
            'hold_reference' => 'Cart With Non-Existent Resume Target',
        ];

        $component = Livewire::test(PosTerminal::class);
        $response = $component->instance()->holdAndResumeDraft($cartA, $metaA, 999999);

        // Partial success (Option 1): Cart A is preserved as a held draft even though target draft failed
        $this->assertFalse($response['success']);
        $this->assertStringContainsString(__('pos.draft_not_found_hint'), $response['message']);
        $this->assertNotNull($response['data']['held_invoice_id']);
        $this->assertNull($response['data']['resumed_draft']);

        $this->assertSame(1, SaleInvoice::where('store_id', $this->store->id)->draft()->count());
        $this->assertSame(1, $component->get('heldCartsCount'));
        $this->assertDatabaseHas('sale_invoices', [
            'id' => $response['data']['held_invoice_id'],
            'status' => SaleInvoiceStatus::Draft->value,
            'hold_reference' => 'Cart With Non-Existent Resume Target',
        ]);
    }

    public function test_hold_and_resume_draft_keeps_held_cart_when_target_draft_was_already_finalized(): void
    {
        $this->actingAs($this->user);

        // Finalize Draft B so it can no longer be resumed
        $draftB = PosCheckoutService::make()->checkout(
            [CartItemDTO::fromArray(['variant_id' => $this->variant->id, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
            ]),
            $this->user->id
        );

        $cartA = [
            [
                'variant_id' => $this->variant->id,
                'qty' => 2,
                'price_type' => 'retail',
            ],
        ];

        $metaA = [
            'store_id' => $this->store->id,
            'company_id' => $this->company->id,
            'payment_method' => 'cash',
            'hold_reference' => 'Cart A Preserved',
        ];

        $component = Livewire::test(PosTerminal::class);
        $response = $component->instance()->holdAndResumeDraft($cartA, $metaA, $draftB->id);

        $this->assertFalse($response['success']);
        $this->assertSame(
            __('pos.draft_already_settled_hint', ['key' => PosTerminal::SHORTCUTS['clear_cart']]),
            $response['message']
        );
        $this->assertNotNull($response['data']['held_invoice_id']);
        $this->assertNull($response['data']['resumed_draft']);

        $this->assertSame(1, SaleInvoice::where('store_id', $this->store->id)->draft()->count());
        $this->assertSame(1, $component->get('heldCartsCount'));
    }

    public function test_draft_rehydration_exposes_effective_minimum_price_for_non_negotiable_variants(): void
    {
        $this->actingAs($this->user);

        $nonNegotiableVariant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'uom_id' => $this->variant->uom_id,
            'retail_price' => 750.00,
            'retail_is_price_negotiable' => false,
            'min_retail_price' => 0.00,
            'wholesale_enabled' => true,
            'wholesale_price' => 680.00,
            'wholesale_is_price_negotiable' => false,
            'min_wholesale_price' => 500.00,
            'wholesale_qty_threshold' => 5,
        ]);

        $draft = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $nonNegotiableVariant->id, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Non-Negotiable Draft Rehydration Test',
            ]),
            $this->user->id
        );

        $rehydrated = PosCheckoutService::make()->getDraftInvoiceForRehydration($draft->id, $this->store->id);

        $this->assertCount(1, $rehydrated['cart_items']);
        $this->assertFalse($rehydrated['cart_items'][0]['retail_is_price_negotiable']);
        $this->assertSame(750.0, $rehydrated['cart_items'][0]['min_retail_price']);
        $this->assertFalse($rehydrated['cart_items'][0]['wholesale_is_price_negotiable']);
        $this->assertSame(680.0, $rehydrated['cart_items'][0]['min_wholesale_price']);
    }

    public function test_hold_and_resume_draft_preserves_card_payment_method(): void
    {
        $this->actingAs($this->user);
        setPermissionsTeamId($this->company->id);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'qty' => 1,
                'price_type' => 'retail',
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'payment_method' => PaymentMethod::Card->value,
                'hold_reference' => 'Visa Pending',
            ])
            ->assertDispatched('cart-held-successful');

        $draft = SaleInvoice::where('store_id', $this->store->id)->draft()->latest()->first();
        $this->assertNotNull($draft);
        $this->assertEquals(PaymentMethod::Card, $draft->payment_method);

        Livewire::test(PosTerminal::class)
            ->call('fetchDraftInvoice', $draft->id)
            ->assertReturned(fn (array $res): bool => $res['success'] === true
                && ($res['data']['payment_method'] ?? null) === PaymentMethod::Card->value);
    }

    public function test_held_draft_blocks_finalizing_deactivated_item_and_flags_it_on_rehydration(): void
    {
        $this->actingAs($this->user);

        $draft = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variant->id, 'qty' => 2, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Inactive Later Draft',
            ]),
            $this->user->id
        );

        // Manager deactivates the variant after the draft was parked
        $this->variant->update(['is_active' => false]);

        // Rehydrating the draft exposes is_active = false and has_inactive_warning = true
        Livewire::test(PosTerminal::class)
            ->call('fetchDraftInvoice', $draft->id)
            ->assertReturned(fn (array $res): bool => $res['success'] === true
                && ($res['data']['has_inactive_warning'] ?? false) === true
                && ($res['data']['cart_items'][0]['is_active'] ?? true) === false);

        // Attempting to finalize the held draft is blocked and keeps the draft intact without deducting stock
        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [[
                'variant_id' => $this->variant->id,
                'qty' => 2,
                'price_type' => 'retail',
            ]], [
                'payment_method' => 'cash',
                'draft_invoice_id' => $draft->id,
            ])
            ->assertNotDispatched('checkout-successful')
            ->assertNotified(__('pos.checkout_failed'));

        $this->assertSame(SaleInvoiceStatus::Draft, $draft->fresh()->status);
        $this->assertSame(50.0, (float) $this->variant->fresh()->quantity);
    }

    public function test_get_held_invoices_escapes_sql_like_wildcards_in_search_query(): void
    {
        $this->actingAs($this->user);

        $holdWithRef = fn (int $storeId, int $variantId, string $reference) => PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $variantId, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $storeId,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => $reference,
            ]),
            $this->user->id
        );

        $holdWithRef($this->store->id, $this->variant->id, '50% Deposit');
        $holdWithRef($this->store->id, $this->variant->id, '500 Deposit');
        $holdWithRef($this->store->id, $this->variant->id, 'VIP_1');
        $holdWithRef($this->store->id, $this->variant->id, 'VIPA1');
        $holdWithRef($this->store->id, $this->variant->id, 'Box\\A');
        $holdWithRef($this->store->id, $this->variant->id, 'BoxA');

        // Cross-store draft with matching reference must stay excluded via filterByStore().
        $otherStore = Store::factory()->create(['company_id' => $this->company->id]);
        $otherUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $otherStore->id,
        ]);
        $this->actingAs($otherUser);

        $otherProduct = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $otherStore->id,
        ]);
        $otherVariant = ProductVariant::factory()->create([
            'product_id' => $otherProduct->id,
            'store_id' => $otherStore->id,
            'quantity' => 10,
            'is_active' => true,
        ]);
        $holdWithRef($otherStore->id, $otherVariant->id, '50% Deposit');

        $this->actingAs($this->user);

        $service = PosCheckoutService::make();

        $percentMatches = $service->getHeldInvoices($this->store->id, '50%');
        $this->assertCount(1, $percentMatches);
        $this->assertSame('50% Deposit', $percentMatches[0]['hold_reference']);

        $underscoreMatches = $service->getHeldInvoices($this->store->id, 'VIP_1');
        $this->assertCount(1, $underscoreMatches);
        $this->assertSame('VIP_1', $underscoreMatches[0]['hold_reference']);

        $backslashMatches = $service->getHeldInvoices($this->store->id, 'Box\\A');
        $this->assertCount(1, $backslashMatches);
        $this->assertSame('Box\\A', $backslashMatches[0]['hold_reference']);
    }
}
