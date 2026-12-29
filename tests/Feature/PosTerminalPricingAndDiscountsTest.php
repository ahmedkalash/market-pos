<?php

namespace Tests\Feature;

use App\DTOs\Checkout\CartItemDTO;
use App\DTOs\Checkout\CheckoutMetaDataDTO;
use App\Enums\PriceType;
use App\Enums\SaleInvoiceStatus;
use App\Exceptions\SaleInvoiceException;
use App\Filament\Pages\PosTerminal;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\UnitOfMeasure;
use App\Services\PosCheckoutService;
use Filament\Notifications\Notification;
use Livewire\Livewire;

class PosTerminalPricingAndDiscountsTest extends PosTerminalTestCase
{
    public function test_checkout_applies_global_discount_correctly(): void
    {
        $this->actingAs($this->user);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 2, // 40.00 subtotal
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'global_discount_type' => 'fixed',
                'global_discount_amount' => 5.00,
                'shipping_cost' => 0,
            ])
            ->assertDispatched('checkout-successful');

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals(35.00, (float) $invoice->total_amount);
        $this->assertEquals(5.00, (float) $invoice->discount_amount);
    }

    public function test_checkout_with_item_level_discount_calculates_properly(): void
    {
        $this->actingAs($this->user);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 2,
                'discount_type' => 'fixed',
                'discount_amount' => 2.00, // $2.00 unit discount * 2 = $4.00 total discount => $36.00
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
        $this->assertEquals(36.00, (float) $invoice->total_amount);
    }

    public function test_checkout_with_dual_percentage_discounts_calculates_properly(): void
    {
        $this->actingAs($this->user);

        // Variant price is $20.00. Qty is 2. Subtotal = 40.00.
        // Item discount 10% -> 2.00 unit discount * 2 = 4.00 total discount.
        // Subtotal after item discount = 36.00.
        // Global discount 10% -> 36.00 * 10% = 3.60.
        // Final total amount = 36.00 - 3.60 = 32.40.
        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 2,
                'discount_type' => 'percentage',
                'discount_amount' => 10,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'global_discount_type' => 'percentage',
                'global_discount_amount' => 10,
                'shipping_cost' => 0,
            ])
            ->assertDispatched('checkout-successful');

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals(40.00, (float) $invoice->subtotal);
        $this->assertEquals(3.60, (float) $invoice->global_discount_amount);
        $this->assertEquals(7.60, (float) $invoice->grand_total_discount);
        $this->assertEquals(32.40, (float) $invoice->total_amount);
    }

    public function test_checkout_with_wholesale_price_type_and_threshold_applies_correct_pricing(): void
    {
        $this->actingAs($this->user);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $uom = UnitOfMeasure::where('company_id', $this->company->id)->first();

        $wholesaleVariant = ProductVariant::factory()->withStock(50)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 25.00,
            'wholesale_enabled' => true,
            'wholesale_price' => 18.00,
            'wholesale_is_price_negotiable' => true,
            'min_wholesale_price' => 15.00,
            'wholesale_qty_threshold' => 5,
        ]);

        $cart = [
            [
                'variant_id' => $wholesaleVariant->id,
                'name' => $wholesaleVariant->full_qualified_name,
                'price_type' => 'wholesale',
                'qty' => 5,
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
        $this->assertEquals(90.00, (float) $invoice->total_amount);
        $this->assertEquals(PriceType::Wholesale, $invoice->items->first()->price_type);
        $this->assertEquals(18.00, (float) $invoice->items->first()->unit_price);
    }

    public function test_checkout_fails_when_item_discount_exceeds_minimum_allowed_price(): void
    {
        $this->actingAs($this->user);

        // Variant price is 20.00, min is 10.00.
        // Discount of 15.00 pushes price to 5.00, which is below the minimum allowed of 10.00.
        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 1,
                'discount_type' => 'fixed',
                'discount_amount' => 15.00,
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

    public function test_checkout_fails_when_global_discount_exceeds_minimum_allowed_total(): void
    {
        $this->actingAs($this->user);

        // Variant price is 20.00, min is 10.00. Qty is 2.
        // Subtotal = 40.00. Minimum allowed total = 20.00.
        // Global fixed discount of 25.00 pushes total to 15.00, which breaches minimum allowed total of 20.00.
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
                'global_discount_type' => 'fixed',
                'global_discount_amount' => 25.00,
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('checkout-successful');

        $this->assertDatabaseMissing('sale_invoices', [
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Finalized,
        ]);
    }

    public function test_wholesale_checkout_rejected_when_quantity_is_below_wholesale_threshold(): void
    {
        $this->actingAs($this->user);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $uom = UnitOfMeasure::where('company_id', $this->company->id)->first();

        $wholesaleVariant = ProductVariant::factory()->withStock(50)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 25.00,
            'wholesale_enabled' => true,
            'wholesale_price' => 18.00,
            'wholesale_is_price_negotiable' => true,
            'min_wholesale_price' => 15.00,
            'wholesale_qty_threshold' => 10,
        ]);

        $cart = [
            [
                'variant_id' => $wholesaleVariant->id,
                'name' => $wholesaleVariant->full_qualified_name,
                'price_type' => 'wholesale',
                'qty' => 5, // Below threshold of 10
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

    public function test_wholesale_checkout_service_throws_exception_when_below_threshold(): void
    {
        $this->actingAs($this->user);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $uom = UnitOfMeasure::where('company_id', $this->company->id)->first();

        $wholesaleVariant = ProductVariant::factory()->withStock(50)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 25.00,
            'wholesale_enabled' => true,
            'wholesale_price' => 18.00,
            'wholesale_is_price_negotiable' => true,
            'min_wholesale_price' => 15.00,
            'wholesale_qty_threshold' => 10,
        ]);

        $cart = [
            [
                'variant_id' => $wholesaleVariant->id,
                'price_type' => 'wholesale',
                'qty' => 4,
            ],
        ];

        $this->expectException(SaleInvoiceException::class);
        $this->expectExceptionMessage(__('sale_invoice.wholesale_min_qty_breached', [
            'item' => $wholesaleVariant->full_qualified_name,
            'min' => 10,
        ]));

        PosCheckoutService::make()->checkout($cart, [
            'store_id' => $this->store->id,
            'company_id' => $this->company->id,
            'payment_method' => 'cash',
        ], $this->user->id);
    }

    public function test_wholesale_checkout_succeeds_when_quantity_meets_or_exceeds_threshold(): void
    {
        $this->actingAs($this->user);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $uom = UnitOfMeasure::where('company_id', $this->company->id)->first();

        $wholesaleVariant = ProductVariant::factory()->withStock(50)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 25.00,
            'wholesale_enabled' => true,
            'wholesale_price' => 18.00,
            'wholesale_is_price_negotiable' => true,
            'min_wholesale_price' => 15.00,
            'wholesale_qty_threshold' => 10,
        ]);

        $cart = [
            [
                'variant_id' => $wholesaleVariant->id,
                'name' => $wholesaleVariant->full_qualified_name,
                'price_type' => 'wholesale',
                'qty' => 12, // Meets and exceeds threshold of 10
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
        $this->assertEquals(216.00, (float) $invoice->total_amount); // 12 * 18.00
        $this->assertEquals(PriceType::Wholesale, $invoice->items->first()->price_type);
        $this->assertEquals(18.00, (float) $invoice->items->first()->unit_price);
        $this->assertEquals(12, $invoice->items->first()->quantity);
    }

    public function test_checkout_rejected_when_item_price_is_non_negotiable_and_discount_is_applied(): void
    {
        $this->actingAs($this->user);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $uom = UnitOfMeasure::where('company_id', $this->company->id)->first();

        $nonNegotiableVariant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 50.00,
            'retail_is_price_negotiable' => false,
        ]);

        $cart = [
            [
                'variant_id' => $nonNegotiableVariant->id,
                'name' => $nonNegotiableVariant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 1,
                'discount_type' => 'fixed',
                'discount_amount' => 5.00, // Not allowed because price is not negotiable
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

    public function test_hold_cart_fails_when_wholesale_threshold_is_not_met(): void
    {
        $this->actingAs($this->user);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $uom = UnitOfMeasure::where('company_id', $this->company->id)->first();

        $wholesaleVariant = ProductVariant::factory()->withStock(50)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 25.00,
            'wholesale_enabled' => true,
            'wholesale_price' => 18.00,
            'wholesale_is_price_negotiable' => true,
            'min_wholesale_price' => 15.00,
            'wholesale_qty_threshold' => 10, // Requires min 10
        ]);

        $cart = [
            [
                'variant_id' => $wholesaleVariant->id,
                'name' => $wholesaleVariant->full_qualified_name,
                'price_type' => 'wholesale',
                'qty' => 3, // Only 3, below threshold of 10
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('cart-held-successful');

        $this->assertDatabaseMissing('sale_invoices', [
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
    }

    public function test_checkout_and_hold_reject_global_discount_on_non_negotiable_variant(): void
    {
        $this->actingAs($this->user);

        $nonNegotiableVariant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'uom_id' => $this->variant->uom_id,
            'retail_price' => 750.00,
            'retail_is_price_negotiable' => false,
            'min_retail_price' => 0.00,
        ]);

        $cart = [
            [
                'variant_id' => $nonNegotiableVariant->id,
                'qty' => 1,
                'price_type' => 'retail',
            ],
        ];

        $meta = [
            'payment_method' => 'cash',
            'global_discount_type' => 'fixed',
            'global_discount_amount' => 10.00,
            'shipping_cost' => 0,
        ];

        $expectedTitle = __('sale_invoice.recalculate_failed');
        $expectedMessage = __('sale_invoice.invoice_discount_breaches_minimum_total');

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, $meta)
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title($expectedTitle)
                    ->body($expectedMessage)
            )
            ->assertNotDispatched('checkout-successful');

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, $meta)
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title($expectedTitle)
                    ->body($expectedMessage)
            )
            ->assertNotDispatched('cart-held-successful');

        $this->assertSame(0, SaleInvoice::where('store_id', $this->store->id)->count());
        $this->assertSame(10.0, (float) $nonNegotiableVariant->fresh()->quantity);
    }

    public function test_checkout_rejects_stale_global_discount_breaching_minimum_total_and_accepts_valid_negotiable_discount(): void
    {
        $this->actingAs($this->user);

        $negotiableVariant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'uom_id' => $this->variant->uom_id,
            'retail_price' => 5000.00,
            'retail_is_price_negotiable' => true,
            'min_retail_price' => 4800.00,
        ]);

        $cart = [
            [
                'variant_id' => $negotiableVariant->id,
                'qty' => 1,
                'price_type' => 'retail',
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'global_discount_type' => 'fixed',
                'global_discount_amount' => 350.00,
                'shipping_cost' => 0,
            ])
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('sale_invoice.recalculate_failed'))
                    ->body(__('sale_invoice.invoice_discount_breaches_minimum_total'))
            )
            ->assertNotDispatched('checkout-successful');

        $this->assertSame(0, SaleInvoice::where('store_id', $this->store->id)->count());
        $this->assertSame(10.0, (float) $negotiableVariant->fresh()->quantity);

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'global_discount_type' => 'fixed',
                'global_discount_amount' => 200.00,
                'shipping_cost' => 0,
            ])
            ->assertDispatched('checkout-successful');

        $invoice = SaleInvoice::where('store_id', $this->store->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals(SaleInvoiceStatus::Finalized, $invoice->status);
        $this->assertEquals(4800.00, (float) $invoice->total_before_tax);
        $this->assertEquals(4800.00, (float) $invoice->total_amount);
        $this->assertSame(9.0, (float) $negotiableVariant->fresh()->quantity);
    }

    public function test_pos_checkout_and_hold_reject_wholesale_when_wholesale_is_disabled(): void
    {
        $this->actingAs($this->user);

        // Case 1: Wholesale disabled with null/0 wholesale_price (prevents $0.00 checkout exploit)
        $disabledWholesaleVariant = ProductVariant::factory()->withStock(50)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'uom_id' => $this->variant->uom_id,
            'retail_price' => 45.00,
            'wholesale_enabled' => false,
            'wholesale_price' => null,
            'wholesale_qty_threshold' => 0,
        ]);

        $cart = [[
            'variant_id' => $disabledWholesaleVariant->id,
            'qty' => 3,
            'price_type' => 'wholesale',
        ]];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, ['payment_method' => 'cash', 'shipping_cost' => 0])
            ->assertNotDispatched('checkout-successful')
            ->assertNotified(__('pos.checkout_failed'));

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, ['payment_method' => 'cash', 'shipping_cost' => 0])
            ->assertNotDispatched('cart-held-successful')
            ->assertNotified(__('pos.cart_hold_failed'));

        $this->assertDatabaseCount('sale_invoices', 0);
        $this->assertSame(50.0, (float) $disabledWholesaleVariant->fresh()->quantity);

        // Case 2: Held draft created while wholesale enabled, then manager disables wholesale before finalization
        $toggleableVariant = ProductVariant::factory()->withStock(50)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'uom_id' => $this->variant->uom_id,
            'retail_price' => 50.00,
            'wholesale_enabled' => true,
            'wholesale_price' => 35.00,
            'wholesale_qty_threshold' => 2,
        ]);

        $draft = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $toggleableVariant->id, 'qty' => 4, 'price_type' => 'wholesale'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
            ]),
            $this->user->id
        );

        $toggleableVariant->update(['wholesale_enabled' => false]);

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [[
                'variant_id' => $toggleableVariant->id,
                'qty' => 4,
                'price_type' => 'wholesale',
            ]], [
                'payment_method' => 'cash',
                'draft_invoice_id' => $draft->id,
            ])
            ->assertNotDispatched('checkout-successful')
            ->assertNotified(__('pos.checkout_failed'));

        $this->assertSame(SaleInvoiceStatus::Draft, $draft->fresh()->status);
        $this->assertSame(50.0, (float) $toggleableVariant->fresh()->quantity);
    }
}
