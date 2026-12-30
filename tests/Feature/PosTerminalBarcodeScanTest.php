<?php

namespace Tests\Feature;

use App\Enums\BarcodeScanStatus;
use App\Filament\Pages\PosTerminal;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Livewire\Livewire;
use Tests\TestCase;

class PosTerminalBarcodeScanTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Store $store;

    protected User $user;

    protected ProductCategory $category;

    protected TaxClass $taxClass;

    protected UnitOfMeasure $uom;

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

        $this->category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $this->taxClass = TaxClass::factory()->create([
            'company_id' => $this->company->id,
        ]);
        $this->uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name_en' => 'Piece',
            'name_ar' => 'قطعة',
        ]);
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function grantPosPermissions(User $user, array $permissions = [
        'access_pos',
        'view_any_sale_invoice',
        'view_sale_invoice',
        'create_sale_invoice',
        'update_sale_invoice',
        'delete_sale_invoice',
        'finalize_sale_invoice',
    ]): void
    {
        setPermissionsTeamId($user->company_id);
        $user->givePermissionTo($permissions);
    }

    /**
     * @param  array<string, mixed>  $productOverrides
     * @param  array<string, mixed>  $variantOverrides
     * @param  array<int, string>  $barcodes
     */
    private function createVariant(
        array $productOverrides = [],
        array $variantOverrides = [],
        array $barcodes = ['6281001234567'],
        ?Company $company = null,
        ?Store $store = null,
    ): ProductVariant {
        $targetCompany = $company ?? $this->company;
        $targetStore = $store ?? $this->store;

        $category = $targetStore->id === $this->store->id
            ? $this->category
            : ProductCategory::factory()->create([
                'company_id' => $targetCompany->id,
                'store_id' => $targetStore->id,
            ]);

        $taxClass = $targetCompany->id === $this->company->id
            ? $this->taxClass
            : TaxClass::factory()->create(['company_id' => $targetCompany->id]);

        $uom = $targetStore->id === $this->store->id
            ? $this->uom
            : UnitOfMeasure::factory()->create([
                'company_id' => $targetCompany->id,
                'store_id' => $targetStore->id,
                'name_en' => 'Piece',
                'name_ar' => 'قطعة',
            ]);

        $product = Product::factory()->create(array_merge([
            'company_id' => $targetCompany->id,
            'store_id' => $targetStore->id,
            'category_id' => $category->id,
            'tax_class_id' => $taxClass->id,
            'name_en' => 'Pepsi Can',
            'name_ar' => 'بيبسي كانز',
            'is_active' => true,
        ], $productOverrides));

        $variant = ProductVariant::factory()->create(array_merge([
            'company_id' => $targetCompany->id,
            'store_id' => $targetStore->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'name_en' => '330ml',
            'name_ar' => '330 مل',
            'retail_price' => 15.00,
            'retail_is_price_negotiable' => false,
            'min_retail_price' => 15.00,
            'wholesale_enabled' => true,
            'wholesale_price' => 12.00,
            'wholesale_is_price_negotiable' => true,
            'min_wholesale_price' => 10.00,
            'wholesale_qty_threshold' => 6,
            'quantity' => 10.000,
            'is_active' => true,
        ], $variantOverrides));

        foreach ($barcodes as $code) {
            ProductBarcode::create([
                'product_variant_id' => $variant->id,
                'barcode' => $code,
            ]);
        }

        return $variant->fresh(['product.category', 'unitOfMeasure', 'barcodes']);
    }

    public function test_scan_barcode_happy_paths_return_rpc_envelope_without_toast_spam(): void
    {
        $this->actingAs($this->user);

        $ean13 = $this->createVariant(barcodes: ['6281001234567', '6281007654321']);
        $ean8 = $this->createVariant(barcodes: ['96385074']);
        $upc = $this->createVariant(barcodes: ['036000291452']);
        $code128 = $this->createVariant(barcodes: ['SKU-AB-123']);

        $component = Livewire::test(PosTerminal::class);

        $cases = [
            ['6281001234567', '6281001234567', $ean13->id],
            ['6281007654321', '6281007654321', $ean13->id], // secondary barcode
            ['96385074', '96385074', $ean8->id],
            ['036000291452', '036000291452', $upc->id],
            ['SKU-AB-123', 'SKU-AB-123', $code128->id],
            ['٦٢٨١٠٠١٢٣٤٥٦٧', '6281001234567', $ean13->id], // Arabic-Indic digits
            ['۶۲۸۱۰۰۱۲۳۴۵۶۷', '6281001234567', $ean13->id], // Persian digits
            ["  6281001234567\r\n", '6281001234567', $ean13->id], // scanner whitespace + CRLF suffix
        ];

        foreach ($cases as [$rawInput, $expectedNormalized, $expectedVariantId]) {
            $response = $component->instance()->scanBarcode($rawInput);

            $this->assertTrue($response['success'], "Expected success for scan input: {$rawInput}");
            $this->assertNull($response['message']);
            $this->assertSame([], $response['errors']);
            $this->assertSame(BarcodeScanStatus::Found->value, $response['data']['status']);
            $this->assertSame($expectedNormalized, $response['data']['barcode']);
            $this->assertSame($expectedVariantId, $response['data']['product']['id']);
        }

        $component->assertNotNotified();
    }

    public function test_scan_barcode_rejects_empty_whitespace_control_only_and_overflow_inputs(): void
    {
        $this->actingAs($this->user);
        $component = Livewire::test(PosTerminal::class);

        $invalidInputs = [
            '',
            '   ',
            "\r\n\t\x00",
            str_repeat('1', 256),
        ];

        foreach ($invalidInputs as $input) {
            $response = $component->instance()->scanBarcode($input);

            $this->assertFalse($response['success']);
            $this->assertNull($response['data']);
            $this->assertArrayHasKey('barcode', $response['errors']);
            $this->assertNotEmpty($response['message']);
        }
    }

    public function test_scan_barcode_rejects_unknown_prefix_out_of_stock_and_inactive_items(): void
    {
        $this->actingAs($this->user);

        $this->createVariant(barcodes: ['6281001234567']);
        $outOfStockVariant = $this->createVariant(variantOverrides: ['quantity' => 0], barcodes: ['6281000000000']);
        $this->createVariant(variantOverrides: ['is_active' => false], barcodes: ['6281000000001']);
        $this->createVariant(productOverrides: ['is_active' => false], barcodes: ['6281000000002']);

        $component = Livewire::test(PosTerminal::class);

        $notFound = $component->instance()->scanBarcode('9999999999999');
        $this->assertFalse($notFound['success']);
        $this->assertSame(BarcodeScanStatus::NotFound->value, $notFound['data']['status']);

        $partialPrefix = $component->instance()->scanBarcode('6281001');
        $this->assertFalse($partialPrefix['success']);
        $this->assertSame(BarcodeScanStatus::NotFound->value, $partialPrefix['data']['status']);

        $outOfStock = $component->instance()->scanBarcode('6281000000000');
        $this->assertFalse($outOfStock['success']);
        $this->assertSame(BarcodeScanStatus::OutOfStock->value, $outOfStock['data']['status']);
        $this->assertSame($outOfStockVariant->full_qualified_name, $outOfStock['data']['product_name']);
        $this->assertSame(0.0, $outOfStock['data']['stock']);

        $inactiveVariant = $component->instance()->scanBarcode('6281000000001');
        $this->assertFalse($inactiveVariant['success']);
        $this->assertSame(BarcodeScanStatus::Inactive->value, $inactiveVariant['data']['status']);

        $inactiveProduct = $component->instance()->scanBarcode('6281000000002');
        $this->assertFalse($inactiveProduct['success']);
        $this->assertSame(BarcodeScanStatus::Inactive->value, $inactiveProduct['data']['status']);
    }

    public function test_unauthenticated_and_unauthorized_users_cannot_scan_barcodes(): void
    {
        $this->get(PosTerminal::getUrl())->assertRedirect();

        /** @var User $noAccessUser */
        $noAccessUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        // Test unauthorized RPC response when access_pos is revoked mid-session
        $this->grantPosPermissions($noAccessUser, ['access_pos']);
        $this->actingAs($noAccessUser);
        $component = Livewire::test(PosTerminal::class);

        setPermissionsTeamId($this->company->id);
        $noAccessUser->revokePermissionTo('access_pos');
        $noAccessUser->unsetRelation('permissions')->unsetRelation('roles');

        $response = $component->instance()->scanBarcode('6281001234567');
        $this->assertFalse($response['success']);
        $this->assertNull($response['data']);
        $this->assertSame(__('pos.unauthorized_action'), $response['message']);
    }

    public function test_minimal_cashier_with_only_access_pos_can_scan_barcodes(): void
    {
        /** @var User $minimalCashier */
        $minimalCashier = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $this->grantPosPermissions($minimalCashier, ['access_pos']);
        $this->createVariant(barcodes: ['6281005555555']);

        $this->actingAs($minimalCashier);
        $response = Livewire::test(PosTerminal::class)->instance()->scanBarcode('6281005555555');

        $this->assertTrue($response['success']);
        $this->assertSame(BarcodeScanStatus::Found->value, $response['data']['status']);
    }

    public function test_multi_store_and_multi_tenant_isolation_for_company_admin_and_cashier(): void
    {
        $storeB = Store::factory()->create(['company_id' => $this->company->id]);
        $otherCompany = Company::factory()->create();
        $otherCompanyStore = Store::factory()->create(['company_id' => $otherCompany->id]);

        $this->createVariant(barcodes: ['1000000000001'], store: $this->store);
        $this->createVariant(barcodes: ['2000000000002'], store: $storeB);
        $this->createVariant(barcodes: ['3000000000003'], company: $otherCompany, store: $otherCompanyStore);

        // Create company-level admin BEFORE actingAs($this->user) so BelongsToStore doesn't auto-fill store_id
        /** @var User $companyAdmin */
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
        ]);
        $this->grantPosPermissions($companyAdmin);
        $this->assertNull($companyAdmin->store_id);

        // Store-level cashier in Store A cannot scan Store B or Company B
        $this->actingAs($this->user);
        $cashierComponent = Livewire::test(PosTerminal::class);
        $this->assertTrue($cashierComponent->instance()->scanBarcode('1000000000001')['success']);
        $this->assertSame(BarcodeScanStatus::NotFound->value, $cashierComponent->instance()->scanBarcode('2000000000002')['data']['status']);
        $this->assertSame(BarcodeScanStatus::NotFound->value, $cashierComponent->instance()->scanBarcode('3000000000003')['data']['status']);

        // Company-level admin without store selected gets store_required
        $this->actingAs($companyAdmin);

        $adminComponent = Livewire::test(PosTerminal::class);
        $this->assertNull($adminComponent->get('storeId'));
        $noStore = $adminComponent->instance()->scanBarcode('1000000000001');
        $this->assertFalse($noStore['success']);
        $this->assertNull($noStore['data']);
        $this->assertSame(__('pos.select_store_first'), $noStore['message']);

        // Select Store A -> redirects & only Store A works after remount
        $adminComponent->call('changeStore', $this->store->id)
            ->assertRedirect(PosTerminal::getUrl());

        $adminStoreAComponent = Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->store->id);
        $this->assertTrue($adminStoreAComponent->instance()->scanBarcode('1000000000001')['success']);
        $this->assertSame(BarcodeScanStatus::NotFound->value, $adminStoreAComponent->instance()->scanBarcode('2000000000002')['data']['status']);
        $this->assertSame(BarcodeScanStatus::NotFound->value, $adminStoreAComponent->instance()->scanBarcode('3000000000003')['data']['status']);

        // Switch to Store B -> redirects & only Store B works after remount
        $adminStoreAComponent->call('changeStore', $storeB->id)
            ->assertRedirect(PosTerminal::getUrl());

        $adminStoreBComponent = Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $storeB->id);
        $this->assertSame(BarcodeScanStatus::NotFound->value, $adminStoreBComponent->instance()->scanBarcode('1000000000001')['data']['status']);
        $this->assertTrue($adminStoreBComponent->instance()->scanBarcode('2000000000002')['success']);
        $this->assertSame(BarcodeScanStatus::NotFound->value, $adminStoreBComponent->instance()->scanBarcode('3000000000003')['data']['status']);
    }

    public function test_end_to_end_scan_hold_and_checkout_reflect_live_stock(): void
    {
        $this->actingAs($this->user);

        $this->createVariant(variantOverrides: ['quantity' => 2.000], barcodes: ['6281008888888']);
        $component = Livewire::test(PosTerminal::class);

        $firstScan = $component->instance()->scanBarcode('6281008888888');
        $this->assertTrue($firstScan['success']);
        $this->assertSame(2.0, $firstScan['data']['product']['stock']);

        $cart = [[
            'variant_id' => $firstScan['data']['product']['id'],
            'qty' => 2,
            'price_type' => 'retail',
        ]];

        // Hold cart does NOT deduct stock
        $component->call('holdCart', $cart, ['payment_method' => 'cash', 'shipping_cost' => 0])
            ->assertDispatched('cart-held-successful');

        $afterHoldScan = $component->instance()->scanBarcode('6281008888888');
        $this->assertTrue($afterHoldScan['success']);
        $this->assertSame(2.0, $afterHoldScan['data']['product']['stock']);

        // Checkout depletes stock to 0 -> immediate re-scan returns out_of_stock
        $component->call('processCheckout', $cart, ['payment_method' => 'cash', 'shipping_cost' => 0])
            ->assertDispatched('checkout-successful');

        $afterCheckoutScan = $component->instance()->scanBarcode('6281008888888');
        $this->assertFalse($afterCheckoutScan['success']);
        $this->assertSame(BarcodeScanStatus::OutOfStock->value, $afterCheckoutScan['data']['status']);
        $this->assertSame(0.0, $afterCheckoutScan['data']['stock']);
    }

    public function test_scan_barcode_messages_and_product_labels_are_localized_in_en_and_ar(): void
    {
        config()->set('app.bilingual_enabled', true);
        $this->actingAs($this->user);

        $this->createVariant(barcodes: ['6281001111111']);
        $this->createVariant(variantOverrides: ['quantity' => 0], barcodes: ['6281002222222']);
        $this->createVariant(variantOverrides: ['is_active' => false], barcodes: ['6281003333333']);

        foreach (['en', 'ar'] as $locale) {
            App::setLocale($locale);
            $component = Livewire::test(PosTerminal::class);

            $found = $component->instance()->scanBarcode('6281001111111');
            $expectedName = $locale === 'ar' ? 'بيبسي كانز - 330 مل' : 'Pepsi Can - 330ml';
            $expectedUom = $locale === 'ar' ? 'قطعة' : 'Piece';
            $this->assertSame($expectedName, $found['data']['product']['name']);
            $this->assertSame($expectedUom, $found['data']['product']['uom_name']);

            $notFound = $component->instance()->scanBarcode('9999999999999');
            $this->assertSame(__('pos.barcode_not_found', ['barcode' => '9999999999999']), $notFound['message']);

            $outOfStock = $component->instance()->scanBarcode('6281002222222');
            $this->assertSame(__('pos.barcode_out_of_stock', ['name' => $expectedName]), $outOfStock['message']);

            $inactive = $component->instance()->scanBarcode('6281003333333');
            $this->assertSame(__('pos.barcode_product_inactive', ['name' => $expectedName]), $inactive['message']);
        }
    }

    public function test_scan_payload_matches_catalog_view_data_and_inactive_items_appear_only_when_searched(): void
    {
        $this->actingAs($this->user);
        App::setLocale('en');

        $activeVariant = $this->createVariant(barcodes: ['7771110001']);
        $inactiveVariant = $this->createVariant(
            productOverrides: ['is_active' => true, 'name_en' => 'Discontinued Soda'],
            variantOverrides: ['is_active' => false, 'name_en' => 'Old Can'],
            barcodes: ['7771110002'],
        );
        $inactiveParentVariant = $this->createVariant(
            productOverrides: ['is_active' => false, 'name_en' => 'Archived Juice'],
            variantOverrides: ['is_active' => true, 'name_en' => '1L Pack'],
            barcodes: ['7771110003'],
        );

        $component = Livewire::test(PosTerminal::class);
        $scanPayload = $component->instance()->scanBarcode('7771110001')['data']['product'];

        // Default browsing (blank search) keeps catalog clean: only active product + active variant
        $catalogProducts = $component->viewData('products')->getCollection();
        $catalogIds = $catalogProducts->pluck('id')->all();

        $this->assertContains($activeVariant->id, $catalogIds);
        $this->assertNotContains($inactiveVariant->id, $catalogIds);
        $this->assertNotContains($inactiveParentVariant->id, $catalogIds);

        $catalogCard = $catalogProducts->firstWhere('id', $activeVariant->id);
        $this->assertSame($catalogCard, $scanPayload);
        $this->assertTrue($scanPayload['is_active']);

        // Searching by variant name surfaces inactive variant with Inactive badge
        $component->set('search', 'Discontinued');
        $variantNameProducts = $component->viewData('products')->getCollection();
        $variantNameIds = $variantNameProducts->pluck('id')->all();

        $this->assertContains($inactiveVariant->id, $variantNameIds);
        $this->assertFalse($variantNameProducts->firstWhere('id', $inactiveVariant->id)['is_active']);
        $component->assertSee(__('pos.inactive'));

        // Searching by product name also surfaces inactive parent product
        $component->set('search', 'Archived Juice');
        $nameSearchProducts = $component->viewData('products')->getCollection();
        $this->assertContains($inactiveParentVariant->id, $nameSearchProducts->pluck('id')->all());
        $component->assertSee(__('pos.inactive'));

        // scanBarcode() strictly rejects both inactive items even though search displays them
        $this->assertSame(
            BarcodeScanStatus::Inactive->value,
            $component->instance()->scanBarcode('7771110002')['data']['status']
        );
        $this->assertSame(
            BarcodeScanStatus::Inactive->value,
            $component->instance()->scanBarcode('7771110003')['data']['status']
        );
    }

    public function test_blade_renders_scanner_ui_ime_guards_fifo_queue_and_accessibility_hooks(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(PosTerminal::class)
            ->assertSee('for="barcodeInput"', false)
            ->assertSee('id="barcodeInput"', false)
            ->assertSee('for="searchInput"', false)
            ->assertSee('id="searchInput"', false)
            ->assertSee('handleBarcodeEnter', false)
            ->assertSee('handleBarcodeEscape', false)
            ->assertSee('clearBarcodeInput', false)
            ->assertSee('flushSearchImmediately', false)
            ->assertSee('focusBarcode()', false)
            ->assertSee('focusSearch()', false)
            ->assertSee('window.PosBarcodeScanner', false)
            ->assertSee('e.isComposing || e.keyCode === 229', false)
            ->assertSee('scanQueue', false)
            ->assertSee('processScanQueue', false)
            ->assertSee('isEditableTarget(document.activeElement)', false)
            ->assertSee('role="status"', false)
            ->assertSee('aria-live="polite"', false)
            ->assertSee('searchQuery.length > 0 || Boolean($wire.search)', false)
            ->assertSee('handleSearchEscape', false)
            ->assertSee('resetCatalogFilters', false)
            ->assertSee('handleUnavailableCardClick', false)
            ->assertSee('pauseScanFeedbackTimer', false)
            ->assertSee('resumeScanFeedbackTimer', false)
            ->assertSee('success: 5000, warning: 8000, error: 10000', false)
            ->assertSee('<span x-show="!isScanning"', false)
            ->assertSee('dir="auto" x-text="$wire.search"', false)
            ->assertSee('item.is_active === false', false)
            ->assertSee(__('pos.scan_barcode_placeholder'))
            ->assertSee(__('pos.search_by_name_placeholder'))
            ->assertSee(__('pos.clear_barcode'))
            ->assertSee(__('pos.filtering_by'))
            ->assertSee(__('pos.scanner_ready'))
            ->assertSee(__('pos.clear_search'))
            ->assertSee(__('pos.scan_button_tooltip'))
            ->assertDontSee('trackSearchInputKeydown', false)
            ->assertDontSee('isLikelyBarcode', false)
            ->assertDontSee('_searchFastKeyCount', false);

        $this->assertSame('F2', PosTerminal::SHORTCUTS['barcode']);
        $this->assertSame('F3', PosTerminal::SHORTCUTS['search']);

        // Empty-state reset button renders when search returns zero results
        $component->set('search', 'DEFINITELY_MISSING_PRODUCT_XYZ_999')
            ->assertSee(__('pos.no_products_found'))
            ->assertSee(__('pos.show_all_products'))
            ->assertSee('resetCatalogFilters()', false);
    }

    public function test_scan_barcode_via_livewire_action_dispatcher_returns_rpc_envelope(): void
    {
        $this->actingAs($this->user);
        $variant = $this->createVariant(barcodes: ['6281004444444']);

        Livewire::test(PosTerminal::class)
            ->call('scanBarcode', '6281004444444')
            ->assertReturned(fn (array $res): bool => $res['success'] === true
                && ($res['data']['status'] ?? null) === BarcodeScanStatus::Found->value
                && ($res['data']['product']['id'] ?? null) === $variant->id)
            ->call('scanBarcode', '9999999999998')
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && ($res['data']['status'] ?? null) === BarcodeScanStatus::NotFound->value);
    }

    public function test_change_store_redirects_and_resets_catalog_filters_on_fresh_mount(): void
    {
        $storeB = Store::factory()->create(['company_id' => $this->company->id]);

        /** @var User $companyAdmin */
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
        ]);
        $this->grantPosPermissions($companyAdmin);

        $this->actingAs($companyAdmin);

        Livewire::test(PosTerminal::class)
            ->call('changeStore', $this->store->id)
            ->assertRedirect(PosTerminal::getUrl());

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->store->id)
            ->set('search', 'Pepsi')
            ->set('categoryId', $this->category->id)
            ->call('changeStore', $storeB->id)
            ->assertRedirect(PosTerminal::getUrl());

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $storeB->id)
            ->assertSet('search', '')
            ->assertSet('categoryId', null);
    }

    public function test_company_admin_and_cashiers_scan_shared_barcode_for_their_active_store_only(): void
    {
        $storeB = Store::factory()->create(['company_id' => $this->company->id]);
        $otherCompany = Company::factory()->create();
        $otherCompanyStore = Store::factory()->create(['company_id' => $otherCompany->id]);

        $sharedCode = '6281001234567';

        $variantA = $this->createVariant(
            productOverrides: ['name_en' => 'Pepsi Store A'],
            variantOverrides: ['retail_price' => 15.00],
            barcodes: [$sharedCode],
            store: $this->store,
        );
        $variantB = $this->createVariant(
            productOverrides: ['name_en' => 'Pepsi Store B'],
            variantOverrides: ['retail_price' => 18.00],
            barcodes: [$sharedCode],
            store: $storeB,
        );
        $this->createVariant(
            productOverrides: ['name_en' => 'Pepsi Other Company'],
            variantOverrides: ['retail_price' => 25.00],
            barcodes: [$sharedCode],
            company: $otherCompany,
            store: $otherCompanyStore,
        );

        // Cashier in Store A resolves Store A's variant
        $this->actingAs($this->user);
        Livewire::test(PosTerminal::class)
            ->call('scanBarcode', $sharedCode)
            ->assertReturned(fn (array $res): bool => $res['success'] === true
                && ($res['data']['product']['id'] ?? null) === $variantA->id
                && (float) ($res['data']['product']['price'] ?? 0) === 15.0);

        // Company Admin resolves Store A when Store A is active, then Store B after switching
        auth()->logout();
        /** @var User $companyAdmin */
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
        ]);
        $this->assertTrue($companyAdmin->isCompanyLevel());
        $this->grantPosPermissions($companyAdmin);
        $this->actingAs($companyAdmin);

        Livewire::test(PosTerminal::class)
            ->call('changeStore', $this->store->id)
            ->assertRedirect(PosTerminal::getUrl());

        Livewire::test(PosTerminal::class)
            ->call('scanBarcode', $sharedCode)
            ->assertReturned(fn (array $res): bool => $res['success'] === true
                && ($res['data']['product']['id'] ?? null) === $variantA->id)
            ->call('changeStore', $storeB->id)
            ->assertRedirect(PosTerminal::getUrl());

        Livewire::test(PosTerminal::class)
            ->call('scanBarcode', $sharedCode)
            ->assertReturned(fn (array $res): bool => $res['success'] === true
                && ($res['data']['product']['id'] ?? null) === $variantB->id
                && (float) ($res['data']['product']['price'] ?? 0) === 18.0);
    }
}
