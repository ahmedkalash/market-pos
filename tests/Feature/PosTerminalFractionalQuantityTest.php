<?php

namespace Tests\Feature;

use App\Enums\BarcodeScanStatus;
use App\Enums\SaleInvoiceStatus;
use App\Filament\Pages\PosTerminal;
use App\Filament\Resources\UnitOfMeasures\Pages\CreateUnitOfMeasure;
use App\Filament\Resources\UnitOfMeasures\Pages\EditUnitOfMeasure;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PosTerminalFractionalQuantityTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Store $store;

    protected User $user;

    protected ProductCategory $category;

    protected TaxClass $taxClass;

    protected UnitOfMeasure $kgUom;

    protected UnitOfMeasure $meterUom;

    protected UnitOfMeasure $pieceUom;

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

        setPermissionsTeamId($this->company->id);
        $this->user->givePermissionTo([
            'access_pos',
            'view_any_sale_invoice',
            'view_sale_invoice',
            'create_sale_invoice',
            'update_sale_invoice',
            'finalize_sale_invoice',
            'delete_sale_invoice',
            'view_any_unit_of_measure',
            'create_unit_of_measure',
            'update_unit_of_measure',
        ]);

        $this->category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $this->taxClass = TaxClass::factory()->create([
            'company_id' => $this->company->id,
            'rate' => 0,
        ]);

        $this->kgUom = UnitOfMeasure::factory()->allowingDecimals(3)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name_en' => 'Kilogram',
            'name_ar' => 'كيلوجرام',
            'abbreviation_en' => 'KG',
            'abbreviation_ar' => 'كجم',
        ]);

        $this->meterUom = UnitOfMeasure::factory()->allowingDecimals(2)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name_en' => 'Meter',
            'name_ar' => 'متر',
            'abbreviation_en' => 'm',
            'abbreviation_ar' => 'م',
        ]);

        $this->pieceUom = UnitOfMeasure::factory()->integerOnly()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name_en' => 'Piece',
            'name_ar' => 'قطعة',
            'abbreviation_en' => 'Pcs',
            'abbreviation_ar' => 'قطعة',
        ]);
    }

    protected function makeVariant(UnitOfMeasure $uom, float $stock, float $retailPrice, string $barcode): ProductVariant
    {
        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'category_id' => $this->category->id,
            'tax_class_id' => $this->taxClass->id,
            'is_active' => true,
        ]);

        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'quantity' => $stock,
            'retail_price' => $retailPrice,
            'wholesale_price' => $retailPrice,
            'is_active' => true,
        ]);

        ProductBarcode::create([
            'product_variant_id' => $variant->id,
            'barcode' => $barcode,
        ]);

        return $variant;
    }

    public function test_pos_terminal_renders_editable_quantity_input_and_uom_decimal_helpers(): void
    {
        $this->actingAs($this->user);

        Livewire::test(PosTerminal::class)
            ->assertOk()
            ->assertSeeHtml('setItemQty(index, $event.target.value, $event.target)')
            ->assertSeeHtml('roundQty(value, allowedDecimals = 0)');
    }

    public function test_scan_barcode_exposes_uom_decimal_flags_including_sub_unit_stock(): void
    {
        $this->actingAs($this->user);
        $variant = $this->makeVariant($this->kgUom, 0.500, 120.00, '6281009990001');

        $component = Livewire::test(PosTerminal::class);
        $response = $component->instance()->scanBarcode('6281009990001');

        $this->assertTrue($response['success']);
        $this->assertSame(BarcodeScanStatus::Found->value, $response['data']['status']);
        $this->assertSame($variant->id, $response['data']['product']['id']);
        $this->assertTrue($response['data']['product']['allow_decimals']);
        $this->assertSame(3, $response['data']['product']['allowed_decimals']);
        $this->assertEqualsWithDelta(0.5, $response['data']['product']['stock'], 0.0001);
    }

    public function test_checkout_succeeds_with_fractional_quantities_for_decimal_uom(): void
    {
        $this->actingAs($this->user);
        $kgVariant = $this->makeVariant($this->kgUom, 10.000, 100.00, '6281009990002');
        $subUnitVariant = $this->makeVariant($this->kgUom, 0.500, 80.00, '6281009990003');

        $cart = [
            [
                'variant_id' => $kgVariant->id,
                'qty' => 1.375,
                'price_type' => 'retail',
                'discount_amount' => 0,
                'discount_type' => 'fixed',
            ],
            [
                'variant_id' => $subUnitVariant->id,
                'qty' => 0.500,
                'price_type' => 'retail',
                'discount_amount' => 0,
                'discount_type' => 'fixed',
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, [
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('checkout-successful')
            ->assertNotified();

        $kgVariant->refresh();
        $subUnitVariant->refresh();

        $this->assertEqualsWithDelta(8.625, (float) $kgVariant->quantity, 0.0001);
        $this->assertEqualsWithDelta(0.000, (float) $subUnitVariant->quantity, 0.0001);

        $invoice = SaleInvoice::where('store_id', $this->store->id)->with('items')->latest()->first();
        $this->assertNotNull($invoice);
        $this->assertSame(SaleInvoiceStatus::Finalized, $invoice->status);
        $this->assertEqualsWithDelta(177.50, (float) $invoice->total_amount, 0.01);
    }

    public function test_checkout_and_hold_block_fractional_quantity_for_integer_only_uom(): void
    {
        $this->actingAs($this->user);
        $pieceVariant = $this->makeVariant($this->pieceUom, 10.000, 25.00, '6281009990004');

        $cart = [
            [
                'variant_id' => $pieceVariant->id,
                'qty' => 1.5,
                'price_type' => 'retail',
                'discount_amount' => 0,
                'discount_type' => 'fixed',
            ],
        ];

        $meta = [
            'store_id' => $this->store->id,
            'company_id' => $this->company->id,
            'payment_method' => 'cash',
            'shipping_cost' => 0,
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $cart, $meta)
            ->assertNotDispatched('checkout-successful');

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, array_merge($meta, ['hold_reference' => 'Invalid Fractional Piece']))
            ->assertNotDispatched('cart-held-successful');

        $this->assertSame(0, SaleInvoice::where('store_id', $this->store->id)->count());
        $this->assertEqualsWithDelta(10.000, (float) $pieceVariant->fresh()->quantity, 0.0001);
    }

    public function test_checkout_blocks_quantities_exceeding_uom_allowed_decimals(): void
    {
        $this->actingAs($this->user);
        $meterVariant = $this->makeVariant($this->meterUom, 10.000, 50.00, '6281009990005');

        $invalidCart = [
            [
                'variant_id' => $meterVariant->id,
                'qty' => 1.125, // 3 decimals, Meter allows max 2
                'price_type' => 'retail',
                'discount_amount' => 0,
                'discount_type' => 'fixed',
            ],
        ];

        $meta = [
            'store_id' => $this->store->id,
            'company_id' => $this->company->id,
            'payment_method' => 'cash',
            'shipping_cost' => 0,
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $invalidCart, $meta)
            ->assertNotDispatched('checkout-successful');

        $validCart = [
            [
                'variant_id' => $meterVariant->id,
                'qty' => 1.25, // 2 decimals allowed
                'price_type' => 'retail',
                'discount_amount' => 0,
                'discount_type' => 'fixed',
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', $validCart, $meta)
            ->assertDispatched('checkout-successful');

        $this->assertEqualsWithDelta(8.75, (float) $meterVariant->fresh()->quantity, 0.001);
    }

    public function test_hold_and_resume_draft_preserves_fractional_quantity_and_uom_decimal_flags(): void
    {
        $this->actingAs($this->user);
        $kgVariant = $this->makeVariant($this->kgUom, 5.000, 60.00, '6281009990006');

        $cart = [
            [
                'variant_id' => $kgVariant->id,
                'qty' => 0.750,
                'price_type' => 'retail',
                'discount_amount' => 0,
                'discount_type' => 'fixed',
            ],
        ];

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, [
                'store_id' => $this->store->id,
                'company_id' => $this->company->id,
                'payment_method' => 'cash',
                'hold_reference' => 'Weighted Draft',
                'shipping_cost' => 0,
            ])
            ->assertDispatched('cart-held-successful');

        $draft = SaleInvoice::where('store_id', $this->store->id)
            ->where('status', SaleInvoiceStatus::Draft)
            ->firstOrFail();

        $component = Livewire::test(PosTerminal::class);
        $rehydrated = $component->instance()->fetchDraftInvoice($draft->id);

        $this->assertTrue($rehydrated['success']);
        $item = $rehydrated['data']['cart_items'][0];
        $this->assertEqualsWithDelta(0.750, $item['qty'], 0.0001);
        $this->assertTrue($item['allow_decimals']);
        $this->assertSame(3, $item['allowed_decimals']);
    }

    public function test_uom_filament_form_creates_and_updates_decimal_settings(): void
    {
        config()->set('app.bilingual_enabled', true);
        $this->actingAs($this->user);

        Livewire::test(CreateUnitOfMeasure::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'name_en' => 'Ton',
                'name_ar' => 'طن',
                'abbreviation_en' => 'T',
                'abbreviation_ar' => 'طن',
                'allow_decimals' => true,
                'allowed_decimals' => 3,
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $created = UnitOfMeasure::where('name_en', 'Ton')->firstOrFail();
        $this->assertTrue($created->allow_decimals);
        $this->assertSame(3, $created->allowed_decimals);

        Livewire::test(EditUnitOfMeasure::class, ['record' => $created->id])
            ->fillForm([
                'allow_decimals' => false,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $created->refresh();
        $this->assertFalse($created->allow_decimals);
        $this->assertSame(0, $created->allowed_decimals);
    }
}
