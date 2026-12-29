<?php

namespace Tests\Feature;

use App\DTOs\Checkout\CartItemDTO;
use App\DTOs\Checkout\CheckoutMetaDataDTO;
use App\DTOs\Checkout\ExtraItemDTO;
use App\Enums\DiscountType;
use App\Enums\ExtraItemActionType;
use App\Enums\InvoiceType;
use App\Enums\MovementType;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SoundType;
use App\Filament\Pages\PosTerminal;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\ShippingDestination;
use App\Models\UnitOfMeasure;
use App\Services\PosCheckoutService;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

class PosTerminalCheckoutTest extends PosTerminalTestCase
{
    public function test_cashier_can_add_products_and_checkout_successfully(): void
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
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('checkout-successful')
            ->assertNotified();

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals(SaleInvoiceStatus::Finalized, $invoice->status);
        $this->assertEquals(40.00, (float) $invoice->total_amount);
    }

    public function test_checkout_deducts_stock_correctly(): void
    {
        $this->actingAs($this->user);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 5,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('checkout-successful');

        $this->variant->refresh();
        $this->assertEquals(45.0, (float) $this->variant->quantity);

        $movement = InventoryMovement::where([
            'reference_type' => SaleInvoice::class,
            'type' => MovementType::Sale,
        ])->latest()->first();

        $this->assertNotNull($movement);
        $this->assertEquals(5.0, (float) $movement->quantity);
    }

    public function test_checkout_applies_shipping_cost_correctly(): void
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

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 10.00,
            ])
            ->assertDispatched('checkout-successful');

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals(10.00, (float) $invoice->shipping_cost);
        $this->assertEquals(30.00, (float) $invoice->total_amount);
    }

    public function test_checkout_fails_on_insufficient_stock(): void
    {
        $this->actingAs($this->user);

        // Variant only has 50 stock, try to buy 100
        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 100,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('checkout-successful');

        // Verify stock was not touched
        $this->variant->refresh();
        $this->assertEquals(50.0, (float) $this->variant->quantity);
    }

    public function test_checkout_with_selected_customer_associates_customer_id(): void
    {
        $this->actingAs($this->user);

        $customer = Customer::factory()->create([
            'company_id' => $this->company->id,
            'is_active' => true,
        ]);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 1,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'customer_id' => $customer->id,
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('checkout-successful');

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals($customer->id, $invoice->customer_id);
    }

    public function test_checkout_with_multiple_variants_deducts_all_stocks_and_creates_items(): void
    {
        $this->actingAs($this->user);

        $product2 = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $uom = UnitOfMeasure::where('company_id', $this->company->id)->first();

        $variant2 = ProductVariant::factory()->withStock(30)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product2->id,
            'uom_id' => $uom->id,
            'retail_price' => 15.00,
        ]);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 2,
            ],
            [
                'variant_id' => $variant2->id,
                'name' => $variant2->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 3,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'global_discount_type' => 'fixed',
                'global_discount_amount' => 5.00,
                'shipping_cost' => 10.00,
            ])
            ->assertDispatched('checkout-successful');

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals(90.00, (float) $invoice->total_amount);
        $this->assertCount(2, $invoice->items);

        $this->variant->refresh();
        $variant2->refresh();
        $this->assertEquals(48.0, (float) $this->variant->quantity);
        $this->assertEquals(27.0, (float) $variant2->quantity);
    }

    public function test_checkout_with_extra_items_addition_and_subtraction_calculates_properly(): void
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
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 5.00,
                'extra_items' => [
                    [
                        'name' => 'Gift Box Wrapping',
                        'action_type' => 'addition',
                        'amount' => 15.00,
                    ],
                    [
                        'name' => 'Promotion Rebate',
                        'action_type' => 'subtraction',
                        'amount' => 5.00,
                    ],
                ],
            ])
            ->assertDispatched('checkout-successful');

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals(10.00, (float) $invoice->extra_items_total);
        $this->assertEquals(55.00, (float) $invoice->total_amount);
        $this->assertCount(2, $invoice->extraItems);
    }

    public function test_checkout_with_shipping_destination_and_custom_cost(): void
    {
        $this->actingAs($this->user);

        $destination = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name' => 'Downtown Express',
            'cost' => 40.00,
        ]);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 1,
            ],
        ];

        // Cashier chose destination (default 40.00) but customized shipping cost to 55.00 and added custom address
        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'shipping_destination_id' => $destination->id,
                'shipping_cost' => 55.00,
                'shipping_address' => 'Building 12, Tahrir St.',
            ])
            ->assertDispatched('checkout-successful');

        $this->assertDatabaseHas('sale_invoices', [
            'store_id' => $this->store->id,
            'shipping_destination_id' => $destination->id,
            'shipping_cost' => 55.00,
            'shipping_address' => 'Building 12, Tahrir St.',
            'status' => SaleInvoiceStatus::Finalized,
        ]);
    }

    public function test_checkout_with_shipping_destination_zero_cost_free_shipping(): void
    {
        $this->actingAs($this->user);

        $destination = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name' => 'Free Delivery Zone',
            'cost' => 0.00,
        ]);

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
                'shipping_destination_id' => $destination->id,
                'shipping_cost' => 0.00,
                'shipping_address' => 'Local Neighborhood',
            ])
            ->assertDispatched('checkout-successful');

        $this->assertDatabaseHas('sale_invoices', [
            'store_id' => $this->store->id,
            'shipping_destination_id' => $destination->id,
            'shipping_cost' => 0.00,
            'shipping_address' => 'Local Neighborhood',
            'status' => SaleInvoiceStatus::Finalized,
        ]);
    }

    public function test_checkout_rejected_when_requested_quantity_exceeds_available_stock(): void
    {
        $this->actingAs($this->user);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $uom = UnitOfMeasure::where('company_id', $this->company->id)->first();

        $lowStockVariant = ProductVariant::factory()->withStock(3)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 30.00,
        ]);

        $cart = [
            [
                'variant_id' => $lowStockVariant->id,
                'name' => $lowStockVariant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 5, // Exceeds available stock of 3
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('checkout-successful');

        $this->assertDatabaseMissing('sale_invoices', [
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Finalized,
        ]);
    }

    public function test_checkout_service_throws_validation_exception_when_exceeding_stock(): void
    {
        $this->actingAs($this->user);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $uom = UnitOfMeasure::where('company_id', $this->company->id)->first();

        $lowStockVariant = ProductVariant::factory()->withStock(2)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 30.00,
        ]);

        $cart = [
            [
                'variant_id' => $lowStockVariant->id,
                'price_type' => 'retail',
                'qty' => 5,
            ],
        ];

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(__('pos.insufficient_stock_error', ['product' => $lowStockVariant->full_qualified_name, 'available' => 2]));

        PosCheckoutService::make()->checkout($cart, [
            'store_id' => $this->store->id,
            'company_id' => $this->company->id,
            'payment_method' => 'cash',
        ], $this->user->id);
    }

    public function test_pos_checkout_service_processes_dto_instances_directly(): void
    {
        $this->actingAs($this->user);

        $cartItems = [
            new CartItemDTO(
                variantId: $this->variant->id,
                quantity: 2.0,
                priceType: PriceType::Retail,
                unitPrice: 20.00
            ),
        ];

        $extraItem = new ExtraItemDTO(
            name: 'Eco Bag',
            actionType: ExtraItemActionType::Addition,
            amount: 2.00
        );

        $metaData = new CheckoutMetaDataDTO(
            storeId: $this->store->id,
            companyId: $this->company->id,
            paymentMethod: PaymentMethod::Cash,
            extraItems: [$extraItem]
        );

        $invoice = PosCheckoutService::make()->checkout($cartItems, $metaData, $this->user->id);

        $this->assertNotNull($invoice);
        $this->assertEquals(SaleInvoiceStatus::Finalized, $invoice->status);
        $this->assertEquals(42.00, (float) $invoice->total_amount);
        $this->assertCount(1, $invoice->extraItems);
        $this->assertEquals('Eco Bag', $invoice->extraItems->first()->name);
    }

    public function test_pos_checkout_service_hold_cart_with_dto_instances_directly(): void
    {
        $this->actingAs($this->user);

        $cartItems = [
            new CartItemDTO(
                variantId: $this->variant->id,
                quantity: 3.0,
                priceType: PriceType::Retail,
                unitPrice: 20.00
            ),
        ];

        $metaData = new CheckoutMetaDataDTO(
            storeId: $this->store->id,
            companyId: $this->company->id,
            paymentMethod: PaymentMethod::Cash,
            globalDiscountType: DiscountType::Fixed,
            globalDiscountAmount: 5.00
        );

        $invoice = PosCheckoutService::make()->holdCart($cartItems, $metaData, $this->user->id);

        $this->assertNotNull($invoice);
        $this->assertEquals(SaleInvoiceStatus::Draft, $invoice->status);
        $this->assertEquals(55.00, (float) $invoice->total_amount);
    }

    public function test_checkout_persists_proper_company_id_and_store_id(): void
    {
        $this->actingAs($this->user);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'price_type' => 'retail',
                'qty' => 1,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('checkout-successful');

        $invoice = SaleInvoice::latest('id')->first();
        $this->assertNotNull($invoice);
        $this->assertSame(SaleInvoiceStatus::Finalized, $invoice->status);
        $this->assertSame($this->company->id, $invoice->company_id);
        $this->assertSame($this->store->id, $invoice->store_id);
    }

    public function test_checkout_creates_invoice_with_translated_pos_notes(): void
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
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('checkout-successful');

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals('Created via POS Terminal', $invoice->notes);
        $this->assertEquals(__('pos.created_via_terminal'), $invoice->notes);
    }

    public function test_checkout_creates_invoice_with_translated_pos_notes_in_arabic(): void
    {
        $this->actingAs($this->user);

        app()->setLocale('ar');

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 1,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('checkout-successful');

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals('تم الإنشاء عبر نقطة البيع', $invoice->notes);
        $this->assertEquals(__('pos.created_via_terminal'), $invoice->notes);
    }

    public function test_checkout_dispatches_event_with_invoice_id_for_thermal_printing(): void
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

        $component = Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('checkout-successful');

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);

        $dispatch = collect(data_get($component->effects, 'dispatches'))->firstWhere('name', 'checkout-successful');
        $this->assertNotNull($dispatch);
        $payload = $dispatch['params'][0] ?? $dispatch['params'];
        $this->assertEquals($invoice->id, $payload['invoice_id']);
        $this->assertEquals($invoice->invoice_number, $payload['invoice_number']);
        $this->assertEquals((float) $invoice->total_amount, (float) $payload['total']);
    }

    public function test_cashier_can_checkout_with_card_payment_and_print_card_receipt(): void
    {
        $this->actingAs($this->user);
        setPermissionsTeamId($this->company->id);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'qty' => 2,
                'price_type' => 'retail',
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => PaymentMethod::Card->value,
            ])
            ->assertDispatched('checkout-successful')
            ->assertNotified(__('pos.checkout_success'));

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals(SaleInvoiceStatus::Finalized, $invoice->status);
        $this->assertEquals(PaymentMethod::Card, $invoice->payment_method);
        $this->assertEquals(40.00, (float) $invoice->total_amount);
        $this->assertSame(48.0, (float) $this->variant->fresh()->quantity);

        $printResponse = $this->get(route('invoice.print', [
            'type' => InvoiceType::SaleInvoice->value,
            'id' => $invoice->id,
        ]));

        $printResponse->assertOk();
        $printResponse->assertSee(PaymentMethod::Card->getLabel(), false);
    }

    public function test_pos_checkout_and_hold_cart_reject_disabled_split_payment_method(): void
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
            ->call('processCheckout', $cart, [
                'payment_method' => 'split',
            ])
            ->assertNotified(__('pos.checkout_failed'))
            ->assertDispatched('play-sound', type: SoundType::Error->value)
            ->assertNotDispatched('checkout-successful');

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'payment_method' => 'split',
            ])
            ->assertNotified(__('pos.cart_hold_failed'))
            ->assertDispatched('play-sound', type: SoundType::Error->value)
            ->assertNotDispatched('cart-held-successful');

        $this->assertSame(0, SaleInvoice::where('store_id', $this->store->id)->count());
        $this->assertSame(50.0, (float) $this->variant->fresh()->quantity);
    }

    public function test_cashier_can_checkout_hold_resume_and_print_with_mobile_wallet_and_instapay(): void
    {
        $this->actingAs($this->user);
        setPermissionsTeamId($this->company->id);

        foreach ([PaymentMethod::MobileWallet, PaymentMethod::Instapay] as $method) {
            $cart = [
                [
                    'variant_id' => $this->variant->id,
                    'qty' => 1,
                    'price_type' => 'retail',
                ],
            ];

            Livewire::test(PosTerminal::class)
                ->call('holdCart', $cart, [
                    'payment_method' => $method->value,
                    'hold_reference' => 'Ref '.$method->value,
                ])
                ->assertDispatched('cart-held-successful');

            $draft = SaleInvoice::where('store_id', $this->store->id)->draft()->latest('id')->first();
            $this->assertNotNull($draft);
            $this->assertEquals($method, $draft->payment_method);

            Livewire::test(PosTerminal::class)
                ->call('fetchDraftInvoice', $draft->id)
                ->assertReturned(fn (array $res): bool => $res['success'] === true
                    && ($res['data']['payment_method'] ?? null) === $method->value);

            Livewire::test(PosTerminal::class)
                ->call('processCheckout', $cart, [
                    'payment_method' => $method->value,
                    'draft_invoice_id' => $draft->id,
                ])
                ->assertDispatched('checkout-successful')
                ->assertNotified(__('pos.checkout_success'));

            $finalized = SaleInvoice::find($draft->id);
            $this->assertNotNull($finalized);
            $this->assertEquals(SaleInvoiceStatus::Finalized, $finalized->status);
            $this->assertEquals($method, $finalized->payment_method);

            $printResponse = $this->get(route('invoice.print', [
                'type' => InvoiceType::SaleInvoice->value,
                'id' => $finalized->id,
            ]));

            $printResponse->assertOk();
            $printResponse->assertSee($method->getLabel(), false);
        }

        $this->assertSame(48.0, (float) $this->variant->fresh()->quantity);
    }

    public function test_pos_checkout_and_hold_block_deactivated_variant_and_inactive_parent_product(): void
    {
        $this->actingAs($this->user);

        // 1. Deactivate the variant directly
        $this->variant->update(['is_active' => false]);

        $cart = [[
            'variant_id' => $this->variant->id,
            'qty' => 1,
            'price_type' => 'retail',
        ]];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, ['payment_method' => 'cash'])
            ->assertNotDispatched('checkout-successful')
            ->assertNotified(__('pos.checkout_failed'));

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, ['payment_method' => 'cash'])
            ->assertNotDispatched('cart-held-successful')
            ->assertNotified(__('pos.cart_hold_failed'));

        $this->assertSame(50.0, (float) $this->variant->fresh()->quantity);
        $this->assertDatabaseCount('sale_invoices', 0);

        // 2. Re-activate variant, deactivate parent product -> still blocked
        $this->variant->update(['is_active' => true]);
        $this->variant->product->update(['is_active' => false]);

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, ['payment_method' => 'cash'])
            ->assertNotDispatched('checkout-successful')
            ->assertNotified(__('pos.checkout_failed'));

        $this->assertSame(50.0, (float) $this->variant->fresh()->quantity);
        $this->assertDatabaseCount('sale_invoices', 0);
    }

    public function test_pos_and_checkout_service_reject_duplicate_variant_ids(): void
    {
        $this->actingAs($this->user);

        $limitedVariant = ProductVariant::factory()->withStock(5)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'uom_id' => $this->variant->uom_id,
            'retail_price' => 20.00,
        ]);

        // Even when combined qty <= stock (2 + 2 <= 5), duplicate variant_id lines must be rejected
        $withinStockDuplicates = [
            ['variant_id' => $limitedVariant->id, 'qty' => 2, 'price_type' => 'retail'],
            ['variant_id' => $limitedVariant->id, 'qty' => 2, 'price_type' => 'retail'],
        ];

        $overflowDuplicates = [
            ['variant_id' => $limitedVariant->id, 'qty' => 4, 'price_type' => 'retail'],
            ['variant_id' => $limitedVariant->id, 'qty' => 4, 'price_type' => 'retail'],
        ];

        // 1. Livewire POS boundary rejects duplicate variant_id lines via distinct rule
        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $withinStockDuplicates, ['payment_method' => 'cash', 'shipping_cost' => 0])
            ->assertNotDispatched('checkout-successful')
            ->assertNotified(__('pos.checkout_failed'));

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $overflowDuplicates, ['payment_method' => 'cash', 'shipping_cost' => 0])
            ->assertNotDispatched('cart-held-successful')
            ->assertNotified(__('pos.cart_hold_failed'));

        $this->assertDatabaseCount('sale_invoices', 0);

        // 2. Direct service holdCart() and checkout() reject duplicate variant_id lines cleanly
        $metaDto = CheckoutMetaDataDTO::fromArray([
            'store_id' => $this->store->id,
            'company_id' => $this->company->id,
            'payment_method' => 'cash',
        ]);

        foreach ([$withinStockDuplicates, $overflowDuplicates] as $payload) {
            $cartDtos = array_map(fn (array $row): CartItemDTO => CartItemDTO::fromArray($row), $payload);

            try {
                PosCheckoutService::make()->holdCart($cartDtos, $metaDto, $this->user->id);
                $this->fail('Expected ValidationException when duplicate variant_id lines are passed to holdCart.');
            } catch (ValidationException $e) {
                $this->assertSame(__('sale_invoice.duplicate_barcode'), $e->validator->errors()->first('cart'));
            }

            try {
                PosCheckoutService::make()->checkout($cartDtos, $metaDto, $this->user->id);
                $this->fail('Expected ValidationException when duplicate variant_id lines are passed to checkout.');
            } catch (ValidationException $e) {
                $this->assertSame(__('sale_invoice.duplicate_barcode'), $e->validator->errors()->first('cart'));
            }
        }

        $this->assertDatabaseCount('sale_invoices', 0);
        $this->assertSame(5.0, (float) $limitedVariant->fresh()->quantity);

        // 3. Fractional exact-stock checkout (0.3 against 0.300 stock) succeeds with single end-comparison rounding
        $decimalUom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'allow_decimals' => true,
            'allowed_decimals' => 3,
        ]);

        $decimalVariant = ProductVariant::factory()->withStock(0.300)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'uom_id' => $decimalUom->id,
            'retail_price' => 100.00,
        ]);

        $exactDecimalInvoice = PosCheckoutService::make()->checkout([
            CartItemDTO::fromArray(['variant_id' => $decimalVariant->id, 'qty' => 0.3, 'price_type' => 'retail']),
        ], $metaDto, $this->user->id);

        $this->assertSame(SaleInvoiceStatus::Finalized, $exactDecimalInvoice->status);
        $this->assertSame(0.0, (float) $decimalVariant->fresh()->quantity);
    }
}
