<?php

namespace Tests\Feature;

use App\DTOs\Checkout\CartItemDTO;
use App\DTOs\Checkout\CheckoutMetaDataDTO;
use App\Filament\Pages\PosTerminal;
use App\Models\SaleInvoice;
use App\Services\PosCheckoutService;
use Livewire\Livewire;

class PosTerminalValidationTest extends PosTerminalTestCase
{
    public function test_checkout_fails_validation_when_cart_is_empty(): void
    {
        $this->actingAs($this->user);

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [], [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('checkout-successful');
    }

    public function test_checkout_fails_validation_when_variant_does_not_exist(): void
    {
        $this->actingAs($this->user);

        $cart = [
            [
                'variant_id' => 999999, // non-existent
                'price_type' => 'retail',
                'qty' => 1,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('checkout-successful');
    }

    public function test_hold_cart_fails_validation_when_cart_is_empty(): void
    {
        $this->actingAs($this->user);

        Livewire::test(PosTerminal::class)
            ->call('holdCart', [], [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('cart-held-successful');
    }

    public function test_checkout_fails_validation_when_quantity_is_zero_or_negative(): void
    {
        $this->actingAs($this->user);

        $cartZeroQty = [
            [
                'variant_id' => $this->variant->id,
                'price_type' => 'retail',
                'qty' => 0,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cartZeroQty, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('checkout-successful');
    }

    public function test_checkout_fails_validation_when_price_type_is_invalid(): void
    {
        $this->actingAs($this->user);

        $cartInvalidPriceType = [
            [
                'variant_id' => $this->variant->id,
                'price_type' => 'invalid_price_type',
                'qty' => 1,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cartInvalidPriceType, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('checkout-successful');
    }

    public function test_checkout_fails_validation_when_item_discount_amount_is_negative(): void
    {
        $this->actingAs($this->user);

        $cartNegativeDiscount = [
            [
                'variant_id' => $this->variant->id,
                'price_type' => 'retail',
                'qty' => 1,
                'discount_type' => 'fixed',
                'discount_amount' => -5.00,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cartNegativeDiscount, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('checkout-successful');
    }

    public function test_checkout_fails_validation_when_global_discount_amount_is_negative(): void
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
                'global_discount_type' => 'fixed',
                'global_discount_amount' => -10.00,
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('checkout-successful');
    }

    public function test_checkout_fails_validation_when_item_discount_amount_provided_without_discount_type(): void
    {
        $this->actingAs($this->user);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'price_type' => 'retail',
                'qty' => 1,
                'discount_amount' => 5.00,
                'discount_type' => null,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('checkout-successful');
    }

    public function test_checkout_fails_validation_when_item_discount_type_provided_without_discount_amount(): void
    {
        $this->actingAs($this->user);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'price_type' => 'retail',
                'qty' => 1,
                'discount_amount' => null,
                'discount_type' => 'fixed',
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('checkout-successful');
    }

    public function test_checkout_fails_validation_when_global_discount_amount_provided_without_discount_type(): void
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
                'global_discount_amount' => 10.00,
                'global_discount_type' => null,
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('checkout-successful');
    }

    public function test_checkout_fails_validation_when_global_discount_type_provided_without_discount_amount(): void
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
                'global_discount_amount' => null,
                'global_discount_type' => 'fixed',
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('checkout-successful');
    }

    public function test_checkout_fails_validation_when_extra_item_is_missing_action_type(): void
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
                'extra_items' => [
                    [
                        'name' => 'Packaging fee',
                        'amount' => 5.00,
                        // missing action_type
                    ],
                ],
            ])
            ->assertNotDispatched('checkout-successful');
    }

    public function test_checkout_fails_validation_when_extra_item_is_missing_name(): void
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
                'extra_items' => [
                    [
                        'amount' => 5.00,
                        'action_type' => 'addition',
                        // missing name
                    ],
                ],
            ])
            ->assertNotDispatched('checkout-successful');
    }

    public function test_checkout_fails_validation_when_extra_item_is_missing_amount(): void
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
                'extra_items' => [
                    [
                        'name' => 'Gift Wrap',
                        'action_type' => 'addition',
                        // missing amount
                    ],
                ],
            ])
            ->assertNotDispatched('checkout-successful');
    }

    public function test_checkout_succeeds_validation_when_extra_items_is_empty_or_null(): void
    {
        $this->actingAs($this->user);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'price_type' => 'retail',
                'qty' => 1,
                'discount_amount' => 0,
                'discount_type' => 'fixed',
            ],
        ];

        // Should succeed without exception when extra_items is [] or null
        $component = Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
                'extra_items' => [],
                'global_discount_amount' => 0,
                'global_discount_type' => 'fixed',
            ]);

        $component->assertDispatched('checkout-successful');
    }

    public function test_checkout_fails_validation_when_payment_method_is_missing(): void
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
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('checkout-successful');
    }

    public function test_checkout_fails_validation_when_payment_method_is_invalid(): void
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
                'payment_method' => 'unsupported_method',
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('checkout-successful');
    }

    public function test_hold_cart_fails_validation_when_payment_method_is_missing(): void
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
            ->call('holdCart', $cart, [
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('cart-held-successful');
    }

    public function test_hold_cart_fails_validation_when_payment_method_is_invalid(): void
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
            ->call('holdCart', $cart, [
                'payment_method' => 'unsupported_method',
                'shipping_cost' => 0,
            ])
            ->assertNotDispatched('cart-held-successful');
    }

    public function test_process_checkout_handles_validation_failure_gracefully_without_throwing_halt(): void
    {
        $this->actingAs($this->user);

        // Call processCheckout with empty cart -> validation fails
        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [], [
                'payment_method' => 'cash',
            ])
            ->assertNotDispatched('checkout-successful');

        $this->assertDatabaseCount('sale_invoices', 0);
    }

    public function test_hold_and_resume_draft_fails_when_validation_fails(): void
    {
        $this->actingAs($this->user);

        $draftB = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variant->id, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
            ]),
            $this->user->id
        );

        $component = Livewire::test(PosTerminal::class);
        // Empty cart triggers Step 1 validation failure -> returns null data and leaves only Draft B
        $response = $component->instance()->holdAndResumeDraft([], [
            'store_id' => $this->store->id,
            'company_id' => $this->company->id,
            'payment_method' => 'cash',
        ], $draftB->id);

        $this->assertFalse($response['success']);
        $this->assertNull($response['data']);
        $this->assertSame(1, SaleInvoice::where('store_id', $this->store->id)->draft()->count());
    }
}
