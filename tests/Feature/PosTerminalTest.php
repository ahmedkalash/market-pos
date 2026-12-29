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
use App\Exceptions\DraftInvoiceUnavailableException;
use App\Exceptions\SaleInvoiceException;
use App\Filament\Pages\PosTerminal;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\InvoiceExtraItemPreset;
use App\Models\Product;
use App\Models\ProductBarcode;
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
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PosTerminalTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Store $store;

    protected User $user;

    protected ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create();
        $this->store = Store::factory()->create(['company_id' => $this->company->id]);
        $this->user = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $this->grantPosPermissions($this->user);

        $category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $taxClass = TaxClass::factory()->create([
            'company_id' => $this->company->id,
        ]);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'category_id' => $category->id,
            'tax_class_id' => $taxClass->id,
        ]);

        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $this->variant = ProductVariant::factory()->withStock(50)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 20.00,
            'retail_is_price_negotiable' => true,
            'min_retail_price' => 10.00,
        ]);
    }

    private function grantPosPermissions(User $user): void
    {
        setPermissionsTeamId($this->company->id);
        $user->givePermissionTo([
            'access_pos',
            'view_any_sale_invoice',
            'view_sale_invoice',
            'create_sale_invoice',
            'update_sale_invoice',
            'delete_sale_invoice',
            'finalize_sale_invoice',
            'create_customer',
            'create_shipping_destination',
        ]);
    }

    public function test_pos_terminal_page_renders_successfully(): void
    {
        $this->actingAs($this->user);

        Livewire::test(PosTerminal::class)
            ->assertSuccessful();
    }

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

    public function test_pos_page_is_not_accessible_without_authentication(): void
    {
        $this->get(PosTerminal::getUrl())
            ->assertRedirect();
    }

    public function test_company_level_user_cannot_checkout_without_selecting_store(): void
    {
        /** @var User $companyAdmin */
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
        ]);
        $this->grantPosPermissions($companyAdmin);

        $this->actingAs($companyAdmin);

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
            ->assertNotDispatched('checkout-successful');

        $this->assertDatabaseMissing('sale_invoices', [
            'company_id' => $this->company->id,
        ]);
    }

    public function test_company_level_user_can_switch_store_and_checkout_successfully(): void
    {
        /** @var User $companyAdmin */
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
        ]);
        $this->grantPosPermissions($companyAdmin);

        $this->actingAs($companyAdmin);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 1,
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('changeStore', $this->store->id)
            ->assertRedirect(PosTerminal::getUrl());

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->store->id)
            ->call('processCheckout', $cart, [
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('checkout-successful');

        $invoice = SaleInvoice::where('company_id', $this->company->id)->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals($this->store->id, $invoice->store_id);
    }

    public function test_company_level_user_cannot_hold_cart_without_selecting_store(): void
    {
        /** @var User $companyAdmin */
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
        ]);
        $this->grantPosPermissions($companyAdmin);

        $this->actingAs($companyAdmin);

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
            ->assertNotDispatched('cart-held-successful');

        $this->assertDatabaseMissing('sale_invoices', [
            'company_id' => $this->company->id,
        ]);
    }

    public function test_company_level_user_cannot_create_shipping_destination_without_selecting_store(): void
    {
        /** @var User $companyAdmin */
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
        ]);
        $this->grantPosPermissions($companyAdmin);

        $this->actingAs($companyAdmin);

        $component = Livewire::test(PosTerminal::class);
        $result = $component->instance()->createShippingDestination([
            'name' => 'Downtown Express',
            'cost' => 15.00,
        ]);

        $this->assertIsArray($result);
        $this->assertFalse($result['success']);
        $this->assertNull($result['data']);
        $this->assertSame(__('pos.select_store_first'), $result['message']);
        $this->assertArrayHasKey('store_id', $result['errors']);
        $this->assertContains(__('pos.select_store_first'), $result['errors']['store_id']);
    }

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

    public function test_shipping_destinations_and_presets_are_isolated_by_store_for_company_level_user(): void
    {
        /** @var User $companyAdmin */
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
        ]);
        $this->grantPosPermissions($companyAdmin);

        $storeA = $this->store;
        $storeB = Store::factory()->create(['company_id' => $this->company->id]);

        $destA = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $storeA->id,
            'name' => 'Destination Store A',
        ]);
        $destB = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
            'name' => 'Destination Store B',
        ]);

        $presetA = InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $storeA->id,
            'invoice_type' => InvoiceType::SaleInvoice,
            'name' => 'Preset Store A',
        ]);
        $presetB = InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
            'invoice_type' => InvoiceType::SaleInvoice,
            'name' => 'Preset Store B',
        ]);

        $this->actingAs($companyAdmin);

        // Initial state: no store selected
        $component = Livewire::test(PosTerminal::class);
        $this->assertEmpty($component->get('shippingDestinationList'));
        $this->assertEmpty($component->instance()->getExtraItemPresets());

        // Select Store A
        $component->call('changeStore', $storeA->id)
            ->assertRedirect(PosTerminal::getUrl());

        $componentA = Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $storeA->id);
        $destIdsA = collect($componentA->get('shippingDestinationList'))->pluck('id')->all();
        $presetIdsA = collect($componentA->instance()->getExtraItemPresets())->pluck('id')->all();
        $this->assertContains($destA->id, $destIdsA);
        $this->assertNotContains($destB->id, $destIdsA);
        $this->assertContains($presetA->id, $presetIdsA);
        $this->assertNotContains($presetB->id, $presetIdsA);

        // Switch to Store B
        $componentA->call('changeStore', $storeB->id)
            ->assertRedirect(PosTerminal::getUrl());

        $componentB = Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $storeB->id);
        $destIdsB = collect($componentB->get('shippingDestinationList'))->pluck('id')->all();
        $presetIdsB = collect($componentB->instance()->getExtraItemPresets())->pluck('id')->all();
        $this->assertContains($destB->id, $destIdsB);
        $this->assertNotContains($destA->id, $destIdsB);
        $this->assertContains($presetB->id, $presetIdsB);
        $this->assertNotContains($presetA->id, $presetIdsB);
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

    public function test_company_level_user_cannot_switch_to_non_existent_or_other_company_store(): void
    {
        /** @var User $companyAdmin */
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
        ]);
        $this->grantPosPermissions($companyAdmin);

        $otherCompany = Company::factory()->create();
        $otherStore = Store::factory()->create(['company_id' => $otherCompany->id]);

        $this->actingAs($companyAdmin);

        $component = Livewire::test(PosTerminal::class)
            ->call('changeStore', 999999)
            ->assertNotified(__('pos.store_not_found'));

        $this->assertNull($component->get('storeId'));

        $component->call('changeStore', $otherStore->id)
            ->assertNotified(__('pos.store_not_found'));

        $this->assertNull($component->get('storeId'));
    }

    public function test_search_filters_strictly_by_name_and_does_not_match_barcodes(): void
    {
        $this->actingAs($this->user);

        $variant1 = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'name_en' => 'Cola Can',
        ]);
        ProductBarcode::create([
            'product_variant_id' => $variant1->id,
            'barcode' => '6281001234567',
        ]);

        $variant2 = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'name_en' => 'Orange Juice',
        ]);
        ProductBarcode::create([
            'product_variant_id' => $variant2->id,
            'barcode' => '6281007654321',
        ]);

        // Name search finds matching variant by name
        $component = Livewire::test(PosTerminal::class)
            ->set('search', 'Cola');

        $products = $component->viewData('products');
        $productIds = collect($products->items())->pluck('id')->all();

        $this->assertContains($variant1->id, $productIds);
        $this->assertNotContains($variant2->id, $productIds);
        $this->assertNotContains($this->variant->id, $productIds);

        // Catalog name search does NOT match barcodes (barcodes belong exclusively to #barcodeInput / scanBarcode())
        $component->set('search', '6281001234567');
        $barcodeSearchIds = collect($component->viewData('products')->items())->pluck('id')->all();
        $this->assertEmpty($barcodeSearchIds);

        // Dedicated barcode scanner RPC resolves the barcode cleanly
        $scanResponse = $component->instance()->scanBarcode('6281001234567');
        $this->assertTrue($scanResponse['success']);
        $this->assertSame($variant1->id, $scanResponse['data']['product']['id']);
    }

    public function test_search_by_product_name_falls_back_when_no_barcode_matches(): void
    {
        $this->actingAs($this->user);

        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'name_en' => 'Cappuccino',
        ]);
        ProductBarcode::create([
            'product_variant_id' => $variant->id,
            'barcode' => '1234987654',
        ]);

        // Search for "Cappuccino" (single token >= 3 chars, but not a barcode)
        $component = Livewire::test(PosTerminal::class)
            ->set('search', 'Cappuccino');

        $products = $component->viewData('products');
        $productIds = collect($products->items())->pluck('id')->all();

        $this->assertContains($variant->id, $productIds);
    }

    public function test_search_by_multi_word_product_name_searches_by_name_directly(): void
    {
        $this->actingAs($this->user);

        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'name_en' => 'Green Herbal Tea',
        ]);

        $component = Livewire::test(PosTerminal::class)
            ->set('search', 'Herbal Tea');

        $products = $component->viewData('products');
        $productIds = collect($products->items())->pluck('id')->all();

        $this->assertContains($variant->id, $productIds);
    }

    public function test_search_by_variant_name_en_and_ar_works_properly(): void
    {
        $this->actingAs($this->user);

        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'name_en' => 'French Vanilla',
            'name_ar' => 'فانيليا فرنسية',
        ]);

        // Search English
        $componentEn = Livewire::test(PosTerminal::class)
            ->set('search', 'Vanilla');
        $productIdsEn = collect($componentEn->viewData('products')->items())->pluck('id')->all();
        $this->assertContains($variant->id, $productIdsEn);

        // Search Arabic
        $componentAr = Livewire::test(PosTerminal::class)
            ->set('search', 'فانيليا');
        $productIdsAr = collect($componentAr->viewData('products')->items())->pluck('id')->all();
        $this->assertContains($variant->id, $productIdsAr);
    }

    public function test_search_by_numeric_product_name_falls_back_when_no_barcode_exists(): void
    {
        $this->actingAs($this->user);

        // Variant with purely numeric name and no barcodes
        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'name_en' => '10025',
        ]);

        $component = Livewire::test(PosTerminal::class)
            ->set('search', '10025');

        $products = $component->viewData('products');
        $productIds = collect($products->items())->pluck('id')->all();

        $this->assertContains($variant->id, $productIds);
    }

    public function test_search_bypasses_barcode_fast_path_for_non_numeric_text(): void
    {
        $this->actingAs($this->user);

        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'name_en' => 'Spare Cable Type C',
        ]);

        $component = Livewire::test(PosTerminal::class)
            ->set('search', 'Cable');

        $products = $component->viewData('products');
        $productIds = collect($products->items())->pluck('id')->all();

        $this->assertContains($variant->id, $productIds);
    }

    public function test_search_by_numeric_model_number_searches_names_without_barcode_fast_path(): void
    {
        $this->actingAs($this->user);

        $variantWithBarcode = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'name_en' => 'Special Gizmo',
        ]);
        ProductBarcode::create([
            'product_variant_id' => $variantWithBarcode->id,
            'barcode' => '777123',
        ]);

        $variantWithName = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'name_en' => 'Model 777 Gizmo',
        ]);

        // Catalog search searches product/variant names directly even for numeric tokens
        $component = Livewire::test(PosTerminal::class)
            ->set('search', '777');

        $productIds = collect($component->viewData('products')->items())->pluck('id')->all();
        $this->assertContains($variantWithName->id, $productIds);
        $this->assertNotContains($variantWithBarcode->id, $productIds);
    }

    public function test_search_with_unmatched_term_returns_empty_results(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(PosTerminal::class)
            ->set('search', 'DEFINITELY_NON_EXISTENT_SEARCH_XYZ_9999');

        $products = $component->viewData('products');
        $productIds = collect($products->items())->pluck('id')->all();

        $this->assertEmpty($productIds);
    }

    public function test_search_respects_store_isolation_even_if_barcode_matches_another_store(): void
    {
        $this->actingAs($this->user);

        $otherStore = Store::factory()->create(['company_id' => $this->company->id]);
        $otherProduct = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $otherStore->id,
        ]);
        $otherVariant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $otherStore->id,
            'product_id' => $otherProduct->id,
            'name_en' => 'Other Store Item',
        ]);
        ProductBarcode::create([
            'product_variant_id' => $otherVariant->id,
            'barcode' => '555666777888',
        ]);

        // Cashier in this->store searches for barcode belonging to otherStore
        $component = Livewire::test(PosTerminal::class)
            ->set('search', '555666777888');

        $products = $component->viewData('products');
        $productIds = collect($products->items())->pluck('id')->all();

        $this->assertNotContains($otherVariant->id, $productIds);
        $this->assertEmpty($productIds);
    }

    public function test_search_with_short_term_searches_name_directly(): void
    {
        $this->actingAs($this->user);

        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->variant->product_id,
            'name_en' => 'Ice Cream',
        ]);

        // Search with 2 characters ('Ic' < 3 chars)
        $component = Livewire::test(PosTerminal::class)
            ->set('search', 'Ic');

        $products = $component->viewData('products');
        $productIds = collect($products->items())->pluck('id')->all();

        $this->assertContains($variant->id, $productIds);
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

    public function test_catalog_paginates_products_with_per_page_setting(): void
    {
        $this->actingAs($this->user);

        // Variant from setUp is 1. Create 12 more variants in the same store (13 total, perPage is 10)
        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'category_id' => $this->variant->product->category_id,
        ]);

        for ($i = 0; $i < 12; $i++) {
            ProductVariant::factory()->create([
                'product_id' => $product->id,
                'store_id' => $this->store->id,
                'is_active' => true,
            ]);
        }

        $component = Livewire::test(PosTerminal::class);

        $viewData = $component->viewData('products');
        $this->assertNotNull($viewData);
        $this->assertEquals(10, $viewData->perPage());
        $this->assertEquals(13, $viewData->total());
        $this->assertCount(10, $viewData->items());
        $this->assertTrue($viewData->hasPages());
        $this->assertEquals(1, $viewData->currentPage());
    }

    public function test_catalog_navigates_between_pages(): void
    {
        $this->actingAs($this->user);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'category_id' => $this->variant->product->category_id,
        ]);

        for ($i = 0; $i < 6; $i++) {
            ProductVariant::factory()->create([
                'product_id' => $product->id,
                'store_id' => $this->store->id,
                'is_active' => true,
            ]);
        }

        Livewire::test(PosTerminal::class)
            ->call('nextPage')
            ->assertSet('paginators.page', 2)
            ->call('previousPage')
            ->assertSet('paginators.page', 1);
    }

    public function test_search_and_category_filters_reset_page(): void
    {
        $this->actingAs($this->user);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'category_id' => $this->variant->product->category_id,
        ]);

        for ($i = 0; $i < 6; $i++) {
            ProductVariant::factory()->create([
                'product_id' => $product->id,
                'store_id' => $this->store->id,
                'is_active' => true,
            ]);
        }

        Livewire::test(PosTerminal::class)
            ->set('paginators.page', 2)
            ->set('search', 'something')
            ->assertSet('paginators.page', 1)
            ->set('paginators.page', 2)
            ->set('categoryId', 999)
            ->assertSet('paginators.page', 1);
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

    public function test_change_store_resets_held_carts_count_and_reference_lists(): void
    {
        $admin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null, // Company-level user
        ]);
        $this->grantPosPermissions($admin);
        $this->actingAs($admin);

        $storeB = Store::factory()->create(['company_id' => $this->company->id]);
        ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
            'name' => 'Store B Shipping Zone',
        ]);

        // Hold a draft in Store A
        PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variant->id, 'qty' => 1, 'price_type' => 'retail'])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Store A Held Cart',
            ]),
            $this->user->id
        );

        Livewire::test(PosTerminal::class)
            ->call('changeStore', $this->store->id)
            ->assertRedirect(PosTerminal::getUrl());

        $component = Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->store->id);

        $this->assertEquals(1, $component->get('heldCartsCount'));

        // Switch to Store B (has 0 held carts)
        $component->call('changeStore', $storeB->id)
            ->assertRedirect(PosTerminal::getUrl());

        $componentB = Livewire::test(PosTerminal::class);

        $this->assertEquals($storeB->id, $componentB->get('storeId'));
        $this->assertEquals(0, $componentB->get('heldCartsCount'));

        $shippingList = $componentB->get('shippingDestinationList');
        $this->assertContains('Store B Shipping Zone', array_column($shippingList, 'name'));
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

    public function test_catalog_view_data_exposes_effective_minimum_price_for_non_negotiable_variants(): void
    {
        $this->actingAs($this->user);

        $nonNegotiableVariant = ProductVariant::factory()->withStock(25)->create([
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

        $component = Livewire::test(PosTerminal::class);
        $products = $component->viewData('products');
        $serialized = collect($products->items())->firstWhere('id', $nonNegotiableVariant->id);

        $this->assertNotNull($serialized);
        $this->assertFalse($serialized['retail_is_price_negotiable']);
        $this->assertSame(750.0, $serialized['min_retail_price']);
        $this->assertFalse($serialized['wholesale_is_price_negotiable']);
        $this->assertSame(680.0, $serialized['min_wholesale_price']);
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

    public function test_pos_terminal_tooltips_and_settled_draft_hints_match_single_source_shortcuts(): void
    {
        $this->actingAs($this->user);
        setPermissionsTeamId($this->company->id);

        App::setLocale('en');
        $response = $this->withSession(['locale' => 'en', 'full_locale' => 'en_US'])
            ->get(PosTerminal::getUrl());

        $response->assertOk();
        $response->assertSee('title="'.__('pos.held_carts', [], 'en').' (F6 / Alt+H)"', false);
        $response->assertDontSee('title="'.__('pos.held_carts', [], 'en').' (F4)"', false);
        $response->assertSee('title="'.__('pos.clear', [], 'en').' (F4)"', false);
        $response->assertSee(__('pos.hold_cart_tooltip', ['key' => 'F8'], 'en'), false);

        $enHint = DraftInvoiceUnavailableException::alreadySettled()->getMessage();
        $this->assertStringContainsString('(F4)', $enHint);
        $this->assertStringNotContainsString('(F7)', $enHint);

        App::setLocale('ar');
        $arHint = DraftInvoiceUnavailableException::alreadySettled()->getMessage();
        $this->assertStringContainsString('(F4)', $arHint);
        $this->assertStringNotContainsString('(F7)', $arHint);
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

    public function test_pos_terminal_renders_enabled_payment_methods_and_coming_soon_split_in_english_and_arabic(): void
    {
        $this->actingAs($this->user);
        setPermissionsTeamId($this->company->id);

        App::setLocale('en');
        $enResponse = $this->withSession(['locale' => 'en', 'full_locale' => 'en_US'])
            ->get(PosTerminal::getUrl());

        $enResponse->assertOk();
        $enResponse->assertSee("selectCheckoutPaymentMethod('cash')", false);
        $enResponse->assertSee("selectCheckoutPaymentMethod('card')", false);
        $enResponse->assertSee("selectCheckoutPaymentMethod('mobile_wallet')", false);
        $enResponse->assertSee("selectCheckoutPaymentMethod('instapay')", false);
        $enResponse->assertSee(__('pos.card_settlement_title', [], 'en'), false);
        $enResponse->assertSee(__('pos.card_settlement_helper', [], 'en'), false);
        $enResponse->assertSee(__('pos.mobile_wallet_settlement_title', [], 'en'), false);
        $enResponse->assertSee(__('pos.mobile_wallet_settlement_helper', [], 'en'));
        $enResponse->assertSee(__('pos.instapay_settlement_title', [], 'en'), false);
        $enResponse->assertSee(__('pos.instapay_settlement_helper', [], 'en'), false);
        $enResponse->assertSee(__('pos.payment_split', [], 'en'), false);
        $enResponse->assertSee(__('pos.coming_soon', [], 'en'), false);

        App::setLocale('ar');
        $arResponse = $this->withSession(['locale' => 'ar', 'full_locale' => 'ar_EG'])
            ->get(PosTerminal::getUrl());

        $arResponse->assertOk();
        $arResponse->assertSee("selectCheckoutPaymentMethod('card')", false);
        $arResponse->assertSee("selectCheckoutPaymentMethod('mobile_wallet')", false);
        $arResponse->assertSee("selectCheckoutPaymentMethod('instapay')", false);
        $arResponse->assertSee(__('pos.card_settlement_title', [], 'ar'), false);
        $arResponse->assertSee(__('pos.card_settlement_helper', [], 'ar'), false);
        $arResponse->assertSee(__('pos.mobile_wallet_settlement_title', [], 'ar'), false);
        $arResponse->assertSee(__('pos.mobile_wallet_settlement_helper', [], 'ar'), false);
        $arResponse->assertSee(__('pos.instapay_settlement_title', [], 'ar'), false);
        $arResponse->assertSee(__('pos.instapay_settlement_helper', [], 'ar'), false);
        $arResponse->assertSee(__('pos.coming_soon', [], 'ar'), false);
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
