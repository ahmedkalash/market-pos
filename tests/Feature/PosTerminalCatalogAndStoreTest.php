<?php

namespace Tests\Feature;

use App\DTOs\Checkout\CartItemDTO;
use App\DTOs\Checkout\CheckoutMetaDataDTO;
use App\Enums\InvoiceType;
use App\Exceptions\DraftInvoiceUnavailableException;
use App\Filament\Pages\PosTerminal;
use App\Models\Company;
use App\Models\InvoiceExtraItemPreset;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Models\User;
use App\Services\PosCheckoutService;
use Illuminate\Support\Facades\App;
use Livewire\Livewire;

class PosTerminalCatalogAndStoreTest extends PosTerminalTestCase
{
    public function test_pos_terminal_page_renders_successfully(): void
    {
        $this->actingAs($this->user);

        Livewire::test(PosTerminal::class)
            ->assertSuccessful();
    }

    public function test_pos_page_is_not_accessible_without_authentication(): void
    {
        $this->get(PosTerminal::getUrl())
            ->assertRedirect();
    }

    public function test_company_level_user_cannot_checkout_without_selecting_store(): void
    {
        Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);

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
        Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);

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
        Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);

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

    public function test_company_level_user_cannot_switch_to_non_existent_or_other_company_store(): void
    {
        Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);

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

    public function test_pos_terminal_tooltips_and_settled_draft_hints_match_single_source_shortcuts(): void
    {
        config()->set('app.bilingual_enabled', true);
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

    public function test_pos_terminal_renders_enabled_payment_methods_and_coming_soon_split_in_english_and_arabic(): void
    {
        config()->set('app.bilingual_enabled', true);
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

    public function test_pos_terminal_is_excluded_from_spa_navigation_and_renders_hardened_assets_and_guards(): void
    {
        $this->actingAs($this->user);
        setPermissionsTeamId($this->company->id);

        $panel = filament()->getPanel('app');
        $this->assertContains(PosTerminal::getUrl(), $panel->getSpaUrlExceptions());

        $response = $this->get(PosTerminal::getUrl());
        $response->assertOk();

        // Self-hosted Vite bundle instead of external CDNs (matches either production build or Vite dev server)
        $response->assertDontSee('cdn.tailwindcss.com', false);
        $response->assertDontSee('unpkg.com/@phosphor-icons/web', false);
        $html = $response->getContent();
        $this->assertTrue(
            str_contains($html, '/build/assets/pos-') || str_contains($html, '/resources/css/pos.css'),
            'Expected POS Terminal to load the Vite-bundled resources/css/pos.css asset.'
        );

        // Morph- & SPA-safe global JS helpers and registration
        $response->assertDontSee('const RpcHandler =', false);
        $response->assertDontSee('function createDefaultModalData()', false);
        $response->assertSee('window.RpcHandler = window.RpcHandler ||', false);
        $response->assertSee('window.createDefaultModalData = window.createDefaultModalData || function', false);
        $response->assertSee('window.registerPosSystemComponent', false);

        // Save Destination double-submit guard, no debug console.log, no fake invoice fallback
        $response->assertSee('isSavingDestination', false);
        $response->assertDontSee("console.log('RPC Response for createShippingDestination:'", false);
        $response->assertDontSee("'INV-001'", false);

        // Shared checkout metadata builder without || 0 coercion
        $response->assertSee('buildCheckoutMetaData(', false);
        $response->assertSee('parseNonNegativeNumber(', false);
        $response->assertDontSee('global_discount_amount: parseFloat(', false);
        $response->assertDontSee('shipping_cost: parseFloat(', false);

        // Hardened decimal inputs (never type="number") and strict validation without silent clamping
        $response->assertDontSee('type="number" x-model="modalData.amount"', false);
        $response->assertDontSee('type="number" x-model="modalData.cost"', false);
        $response->assertDontSee('type="number" x-model.number="modalData.newItem.amount"', false);
        $response->assertSee('isEmpty: true', false);
        $response->assertSee('/^-?(?:\\d+(?:\\.\\d+)?|\\.\\d+)$/.test(normalized)', false);
        $response->assertDontSee('amount = 100;', false);
        $response->assertDontSee('amount = this.modalData.subtotal;', false);
    }

    public function test_company_level_user_auto_selects_sole_active_store_on_mount_and_can_checkout_directly(): void
    {
        // Inactive sibling stores must not prevent auto-selecting the sole active store
        Store::factory()->create(['company_id' => $this->company->id, 'is_active' => false]);

        /** @var User $companyAdmin */
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
        ]);
        $this->grantPosPermissions($companyAdmin);

        $this->actingAs($companyAdmin);
        $sessionKey = $companyAdmin->posActiveStoreSessionKey();
        session()->forget($sessionKey);

        $cart = [
            [
                'variant_id' => $this->variant->id,
                'name' => $this->variant->full_qualified_name,
                'price_type' => 'retail',
                'qty' => 1,
            ],
        ];

        $component = Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->store->id)
            ->assertSet('storeName', $this->store->name);

        $this->assertCount(1, $component->get('storeList'));
        $this->assertSame($this->store->id, session($sessionKey));

        $component->call('processCheckout', $cart, [
            'payment_method' => 'cash',
            'shipping_cost' => 0,
        ])->assertDispatched('checkout-successful');

        $this->assertDatabaseHas('sale_invoices', [
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
    }

    public function test_company_level_user_with_multiple_active_stores_does_not_auto_select(): void
    {
        Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);

        /** @var User $companyAdmin */
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
        ]);
        $this->grantPosPermissions($companyAdmin);

        $this->actingAs($companyAdmin);
        $sessionKey = $companyAdmin->posActiveStoreSessionKey();
        session()->forget($sessionKey);

        $component = Livewire::test(PosTerminal::class)
            ->assertSet('storeId', null)
            ->assertSet('storeName', __('pos.select_store'));

        $this->assertCount(2, $component->get('storeList'));
        $this->assertFalse(session()->has($sessionKey));
    }

    public function test_company_level_user_with_zero_active_stores_mounts_cleanly_with_empty_catalog(): void
    {
        $this->store->update(['is_active' => false]);

        /** @var User $companyAdmin */
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
        ]);
        $this->grantPosPermissions($companyAdmin);

        $this->actingAs($companyAdmin);
        $sessionKey = $companyAdmin->posActiveStoreSessionKey();
        session()->forget($sessionKey);

        $component = Livewire::test(PosTerminal::class)
            ->assertSuccessful()
            ->assertSet('storeId', null)
            ->assertSet('storeName', __('pos.select_store'));

        $this->assertSame([], $component->get('storeList'));
        $this->assertFalse(session()->has($sessionKey));
    }

    public function test_company_level_user_persisted_store_deactivation_auto_selects_sole_remaining_or_clears_when_multiple_remain(): void
    {
        $storeB = Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);

        /** @var User $companyAdmin */
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
        ]);
        $this->grantPosPermissions($companyAdmin);

        $this->actingAs($companyAdmin);
        $sessionKey = $companyAdmin->posActiveStoreSessionKey();

        // Case 1: Persisted store deactivated with exactly 1 other active store remaining -> auto-selects storeB
        session()->put($sessionKey, $this->store->id);
        $this->store->update(['is_active' => false]);

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $storeB->id)
            ->assertSet('storeName', $storeB->name);
        $this->assertSame($storeB->id, session($sessionKey));

        // Case 2: Persisted store deactivated with 2+ other active stores remaining -> clears session and stays null
        $storeC = Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);
        $this->store->update(['is_active' => true]);

        session()->put($sessionKey, $storeB->id);
        $storeB->update(['is_active' => false]);

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', null)
            ->assertSet('storeName', __('pos.select_store'));
        $this->assertFalse(session()->has($sessionKey));
    }

    public function test_pos_terminal_store_dropdown_uses_reactive_can_switch_store_getter(): void
    {
        $this->actingAs($this->user);
        setPermissionsTeamId($this->company->id);

        $response = $this->get(PosTerminal::getUrl());
        $response->assertOk();

        $response->assertDontSee('$wire.storeList.length > 1', false);
        $response->assertSee('get canSwitchStore()', false);
        $response->assertSee('this.stores.some(s => s.id !== this.storeId)', false);
        $response->assertSee('@click="canSwitchStore ? open = !open : null"', false);
        $response->assertSee(':class="canSwitchStore ? \'cursor-pointer\' : \'cursor-default\'"', false);
        $response->assertSee('x-show="canSwitchStore"', false);
    }
}
