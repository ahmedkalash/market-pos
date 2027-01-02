<?php

namespace Tests\Feature\ActiveLifecycle;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\DTOs\Checkout\CartItemDTO;
use App\DTOs\Checkout\CheckoutMetaDataDTO;
use App\Enums\InvoiceType;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\Roles;
use App\Enums\SaleInvoiceStatus;
use App\Exceptions\PurchaseInvoiceException;
use App\Exceptions\SaleInvoiceException;
use App\Filament\Pages\Auth\ForgotPassword;
use App\Filament\Pages\PosTerminal;
use App\Filament\Resources\ProductCategories\Pages\ListProductCategories;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Filament\Resources\PurchaseInvoices\Pages\CreatePurchaseInvoice;
use App\Filament\Resources\PurchaseReturns\Pages\CreatePurchaseReturn;
use App\Filament\Resources\SaleInvoices\Pages\CreateSaleInvoice;
use App\Filament\Resources\SaleReturnInvoices\Pages\CreateSaleReturnInvoice;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Filament\Resources\Stores\Pages\ListStores;
use App\Filament\Resources\Stores\RelationManagers\UsersRelationManager;
use App\Models\Attribute;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InvoiceExtraItemPreset;
use App\Models\OtpVerification;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceItem;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Vendor;
use App\Services\PosCheckoutService;
use App\Services\PurchaseInvoiceService;
use App\Services\SaleInvoiceService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Text;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class CrossStoreDropdownsPosAndAuthTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $storeA;

    private Store $storeB;

    private User $companyAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        setPermissionsTeamId($this->company->id);

        $this->storeA = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_en' => 'Store A',
            'name_ar' => 'فرع أ',
            'is_active' => true,
        ]);

        $this->storeB = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_en' => 'Store B',
            'name_ar' => 'فرع ب',
            'is_active' => true,
        ]);

        $this->companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->companyAdmin->assignRole(Roles::COMPANY_ADMIN->value);
    }

    public function test_back_office_sale_and_purchase_finalization_block_drafts_containing_deactivated_variants_or_products(): void
    {
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'is_active' => true]);
        $variant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 100,
            'purchase_price' => 50,
            'is_active' => true,
        ]);
        $vendor = Vendor::create(['company_id' => $this->company->id, 'name' => 'Vendor A', 'is_active' => true]);

        $saleDraft = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'status' => SaleInvoiceStatus::Draft,
            'payment_method' => PaymentMethod::Cash,
            'created_by' => $this->companyAdmin->id,
        ]);
        SaleInvoiceItem::create([
            'sale_invoice_id' => $saleDraft->id,
            'product_variant_id' => $variant->id,
            'price_type' => PriceType::Retail,
            'quantity' => 2,
            'unit_price' => 100,
            'subtotal' => 200,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 200,
        ]);

        $purchaseDraft = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'vendor_id' => $vendor->id,
            'invoice_number' => 'PI-DEC1-001',
            'status' => PurchaseInvoiceStatus::Draft,
            'received_at' => now(),
            'created_by' => $this->companyAdmin->id,
        ]);
        PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $purchaseDraft->id,
            'product_variant_id' => $variant->id,
            'quantity' => 2,
            'unit_cost' => 50,
            'subtotal' => 100,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 100,
        ]);

        // Deactivate variant after draft creation -> both SaleInvoiceService & PurchaseInvoiceService finalize() MUST block (Decision #1)
        $variant->update(['is_active' => false]);

        try {
            SaleInvoiceService::make()->finalize($saleDraft, userId: $this->companyAdmin->id);
            $this->fail('Expected SaleInvoiceException for inactive variant.');
        } catch (SaleInvoiceException $e) {
            $this->assertStringContainsString($variant->full_qualified_name, $e->getMessage());
        }

        try {
            PurchaseInvoiceService::make()->finalize($purchaseDraft);
            $this->fail('Expected PurchaseInvoiceException for inactive variant.');
        } catch (PurchaseInvoiceException $e) {
            $this->assertStringContainsString($variant->full_qualified_name, $e->getMessage());
        }

        // Reactivate variant, deactivate parent product -> still blocked
        $variant->update(['is_active' => true]);
        $product->update(['is_active' => false]);

        try {
            SaleInvoiceService::make()->finalize($saleDraft, userId: $this->companyAdmin->id);
            $this->fail('Expected SaleInvoiceException for inactive parent product.');
        } catch (SaleInvoiceException $e) {
            $this->assertStringContainsString($variant->full_qualified_name, $e->getMessage());
        }

        // Reactivate parent product -> both finalize cleanly
        $product->update(['is_active' => true]);
        SaleInvoiceService::make()->finalize($saleDraft, userId: $this->companyAdmin->id);
        PurchaseInvoiceService::make()->finalize($purchaseDraft);

        $this->assertTrue($saleDraft->fresh()->isFinalized());
        $this->assertTrue($purchaseDraft->fresh()->isFinalized());
    }

    public function test_back_office_product_search_handles_null_store_id_safely_and_excludes_inactive_variants(): void
    {
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $activeProduct = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_en' => 'Matcha Green Tea',
            'name_ar' => 'شاي ماتشا',
            'is_active' => true,
        ]);
        $activeVariant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $activeProduct->id,
            'uom_id' => $uom->id,
            'name_en' => 'Active Tin',
            'name_ar' => 'علبة نشطة',
            'is_active' => true,
        ]);
        $inactiveVariant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $activeProduct->id,
            'uom_id' => $uom->id,
            'name_en' => 'Inactive Tin',
            'name_ar' => 'علبة معطلة',
            'is_active' => false,
        ]);

        $this->actingAs($this->companyAdmin);

        // SaleInvoiceForm: null store_id returns [] safely (no TypeError), selected store excludes inactive variant
        $saleCreate = Livewire::test(CreateSaleInvoice::class);
        $saleSearchField = $saleCreate->instance()->form->getFlatFields(withHidden: true)['product_search'];
        $this->assertSame([], $saleSearchField->getSearchResults('Matcha'));

        $saleCreate->set('data.store_id', $this->storeA->id);
        $saleResults = $saleCreate->instance()->form->getFlatFields(withHidden: true)['product_search']->getSearchResults('Matcha');
        $this->assertArrayHasKey($activeVariant->id, $saleResults);
        $this->assertArrayNotHasKey($inactiveVariant->id, $saleResults);

        // PurchaseInvoiceForm: same null safety & active filtering
        $purchaseCreate = Livewire::test(CreatePurchaseInvoice::class);
        $purchaseSearchField = $purchaseCreate->instance()->form->getFlatFields(withHidden: true)['product_search'];
        $this->assertSame([], $purchaseSearchField->getSearchResults('Matcha'));

        $purchaseCreate->set('data.store_id', $this->storeA->id);
        $purchaseResults = $purchaseCreate->instance()->form->getFlatFields(withHidden: true)['product_search']->getSearchResults('Matcha');
        $this->assertArrayHasKey($activeVariant->id, $purchaseResults);
        $this->assertArrayNotHasKey($inactiveVariant->id, $purchaseResults);
    }

    public function test_store_cascaded_dropdowns_and_reactive_presets_isolate_stores(): void
    {
        $catA = ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'is_active' => true]);
        $catB = ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeB->id, 'is_active' => true]);

        $destA = ShippingDestination::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'name' => 'Dest A', 'is_active' => true]);
        $destB = ShippingDestination::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeB->id, 'name' => 'Dest B', 'is_active' => true]);

        $presetSaleA = InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'invoice_type' => InvoiceType::SaleInvoice,
            'name' => 'Store A Packaging',
            'is_active' => true,
        ]);
        $presetSaleB = InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'invoice_type' => InvoiceType::SaleInvoice,
            'name' => 'Store B Packaging',
            'is_active' => true,
        ]);
        $presetInactiveA = InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'invoice_type' => InvoiceType::SaleInvoice,
            'name' => 'Inactive Preset A',
            'is_active' => false,
        ]);

        $this->actingAs($this->companyAdmin);

        // 1. ProductForm: category_id scoped to selected store & cleared on store switch
        $productCreate = Livewire::test(ListProducts::class)
            ->mountAction('create')
            ->set('mountedActions.0.data.store_id', $this->storeA->id);
        $categoryOptionsA = $productCreate->instance()
            ->getSchema($productCreate->instance()->getMountedActionSchemaName())
            ->getFlatFields(withHidden: true)['category_id']
            ->getOptions();
        $this->assertArrayHasKey($catA->id, $categoryOptionsA);
        $this->assertArrayNotHasKey($catB->id, $categoryOptionsA);

        $productCreate->set('mountedActions.0.data.category_id', $catA->id)
            ->set('mountedActions.0.data.store_id', $this->storeB->id)
            ->assertSet('mountedActions.0.data.category_id', null);

        // 2. SaleInvoiceForm: shipping_destination_id scoped to store & cleared on store switch
        $saleCreate = Livewire::test(CreateSaleInvoice::class)
            ->set('data.store_id', $this->storeA->id);
        $shipOptionsA = $saleCreate->instance()->form->getFlatFields(withHidden: true)['shipping_destination_id']->getOptions();
        $this->assertArrayHasKey($destA->id, $shipOptionsA);
        $this->assertArrayNotHasKey($destB->id, $shipOptionsA);

        // Reactive preset select inside extraItems repeater reads parent $get('../../store_id')
        $saleCreate->set('data.extraItems', ['row_1' => ['name' => '', 'action_type' => 'addition', 'amount' => 0]]);
        $presetField = $saleCreate->instance()->form->getComponentByStatePath('extraItems.row_1.invoice_extra_item_preset_id');
        $this->assertNotNull($presetField);
        $presetOptions = $presetField->getOptions();
        $this->assertArrayHasKey($presetSaleA->id, $presetOptions);
        $this->assertArrayNotHasKey($presetSaleB->id, $presetOptions);
        $this->assertArrayNotHasKey($presetInactiveA->id, $presetOptions);

        // Also verify reactive extraItems preset select on PurchaseInvoice, SaleReturnInvoice, and PurchaseReturn
        $presetPurchaseA = InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'invoice_type' => InvoiceType::PurchaseInvoice,
            'name' => 'Store A Freight',
            'is_active' => true,
        ]);
        $presetPurchaseB = InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'invoice_type' => InvoiceType::PurchaseInvoice,
            'name' => 'Store B Freight',
            'is_active' => true,
        ]);
        $presetSaleRetA = InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'invoice_type' => InvoiceType::SaleReturn,
            'name' => 'Store A Restock',
            'is_active' => true,
        ]);
        $presetSaleRetB = InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'invoice_type' => InvoiceType::SaleReturn,
            'name' => 'Store B Restock',
            'is_active' => true,
        ]);
        $presetPurchRetA = InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'invoice_type' => InvoiceType::PurchaseReturn,
            'name' => 'Store A Credit',
            'is_active' => true,
        ]);
        $presetPurchRetB = InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'invoice_type' => InvoiceType::PurchaseReturn,
            'name' => 'Store B Credit',
            'is_active' => true,
        ]);

        foreach ([
            [CreatePurchaseInvoice::class, $presetPurchaseA->id, $presetPurchaseB->id],
            [CreateSaleReturnInvoice::class, $presetSaleRetA->id, $presetSaleRetB->id],
            [CreatePurchaseReturn::class, $presetPurchRetA->id, $presetPurchRetB->id],
        ] as [$pageClass, $expectedAId, $excludedBId]) {
            $formTest = Livewire::test($pageClass)
                ->set('data.store_id', $this->storeA->id)
                ->set('data.extraItems', ['row_1' => ['name' => '', 'action_type' => 'addition', 'amount' => 0]]);
            $field = $formTest->instance()->form->getComponentByStatePath('extraItems.row_1.invoice_extra_item_preset_id', withHidden: true);
            $this->assertNotNull($field, "{$pageClass} missing extraItems preset field.");
            $opts = $field->getOptions();
            $this->assertArrayHasKey($expectedAId, $opts, "{$pageClass} missing Store A preset.");
            $this->assertArrayNotHasKey($excludedBId, $opts, "{$pageClass} leaked Store B preset.");
        }

        // Switching store clears shipping_destination_id, shipping_cost, extraItems
        $saleCreate->set('data.shipping_destination_id', $destA->id)
            ->set('data.store_id', $this->storeB->id)
            ->assertSet('data.shipping_destination_id', null)
            ->assertSet('data.shipping_cost', 0)
            ->assertSet('data.extraItems', []);

        // 3. VariantsRelationManager scopes uom_id & attribute_id filters to owner product's store
        $uomA = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $uomB = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeB->id]);
        $attrA = Attribute::create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'name_en' => 'ColorA', 'name_ar' => 'لون أ']);
        $attrB = Attribute::create(['company_id' => $this->company->id, 'store_id' => $this->storeB->id, 'name_en' => 'ColorB', 'name_ar' => 'لون ب']);
        $productA = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);

        $variantsRm = Livewire::test(VariantsRelationManager::class, [
            'ownerRecord' => $productA,
            'pageClass' => EditProduct::class,
        ]);
        $rmFilterFields = $variantsRm->instance()->getTableFiltersForm()->getFlatFields(withHidden: true);
        $uomSelect = $rmFilterFields['uom_id.values'] ?? $rmFilterFields['uom_id.value'];
        $uomFilterOptions = ($uomSelect->isSearchable() && ! $uomSelect->isPreloaded())
            ? $uomSelect->getSearchResults('')
            : $uomSelect->getOptions();
        $this->assertArrayHasKey($uomA->id, $uomFilterOptions);
        $this->assertArrayNotHasKey($uomB->id, $uomFilterOptions);

        // 4. ProductCategoryForm preserves an already-assigned inactive parent_id on edit while scoping to store
        $inactiveParentA = ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'is_active' => false]);
        $otherInactiveA = ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'is_active' => false]);
        $childCatA = ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'parent_id' => $inactiveParentA->id, 'is_active' => true]);

        $catList = Livewire::test(ListProductCategories::class)
            ->mountTableAction('edit', $childCatA);
        $editSchema = $catList->instance()->getSchema($catList->instance()->getMountedActionSchemaName());
        $editFields = $editSchema->getFlatFields(withHidden: true);
        $this->assertTrue($editFields['store_id']->isDisabled());
        $parentOptions = $editFields['parent_id']->getOptions();
        $this->assertArrayHasKey($inactiveParentA->id, $parentOptions);
        $this->assertArrayHasKey($catA->id, $parentOptions);
        $this->assertArrayNotHasKey($otherInactiveA->id, $parentOptions);
        $this->assertArrayNotHasKey($catB->id, $parentOptions);
    }

    public function test_pos_terminal_enforces_active_customer_shipping_and_mid_tab_store_deactivation(): void
    {
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id]);
        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'is_active' => true]);
        $variant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 25,
            'is_active' => true,
        ]);
        $customer = Customer::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);
        $destination = ShippingDestination::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->storeA->id, 'name' => 'Zone A', 'cost' => 15, 'is_active' => true]);
        InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'invoice_type' => InvoiceType::SaleInvoice,
            'is_active' => true,
        ]);

        // Hold a cart with active customer & shipping destination
        $heldInvoice = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $variant->id, 'qty' => 2, 'price_type' => PriceType::Retail->value])],
            CheckoutMetaDataDTO::fromArray([
                'company_id' => $this->company->id,
                'store_id' => $this->storeA->id,
                'customer_id' => $customer->id,
                'shipping_destination_id' => $destination->id,
                'shipping_cost' => 15,
                'payment_method' => PaymentMethod::Cash->value,
            ]),
            $this->companyAdmin->id,
        );

        // Now deactivate customer & shipping destination -> rehydration exposes warning flags and checkout blocks!
        $customer->update(['is_active' => false]);
        $destination->update(['is_active' => false]);

        $rehydrated = PosCheckoutService::make()->getDraftInvoiceForRehydration($heldInvoice->id, $this->storeA->id);
        $this->assertFalse($rehydrated['customer_is_active']);
        $this->assertFalse($rehydrated['shipping_destination_is_active']);

        try {
            PosCheckoutService::make()->checkout(
                [CartItemDTO::fromArray(['variant_id' => $variant->id, 'qty' => 2, 'price_type' => PriceType::Retail->value])],
                CheckoutMetaDataDTO::fromArray([
                    'company_id' => $this->company->id,
                    'store_id' => $this->storeA->id,
                    'customer_id' => $customer->id,
                    'payment_method' => PaymentMethod::Cash->value,
                ]),
                $this->companyAdmin->id,
            );
            $this->fail('Expected ValidationException for inactive customer.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('meta.customer_id', $e->errors());
        }

        try {
            PosCheckoutService::make()->checkout(
                [CartItemDTO::fromArray(['variant_id' => $variant->id, 'qty' => 2, 'price_type' => PriceType::Retail->value])],
                CheckoutMetaDataDTO::fromArray([
                    'company_id' => $this->company->id,
                    'store_id' => $this->storeA->id,
                    'shipping_destination_id' => $destination->id,
                    'shipping_cost' => 15,
                    'payment_method' => PaymentMethod::Cash->value,
                ]),
                $this->companyAdmin->id,
            );
            $this->fail('Expected ValidationException for inactive shipping destination.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('meta.shipping_destination_id', $e->errors());
        }

        // Mid-tab store deactivation in PosTerminal rejects checkout, holdCart, discardDraftInvoice, createShippingDestination, and getExtraItemPresets
        $this->actingAs($this->companyAdmin);
        setPermissionsTeamId($this->company->id);
        session()->put($this->companyAdmin->posActiveStoreSessionKey(), $this->storeA->id);

        $pos = Livewire::test(PosTerminal::class)->assertSet('storeId', $this->storeA->id);
        $this->assertNotEmpty($pos->instance()->getExtraItemPresets());

        // Deactivate Store A while tab is open
        $this->storeA->update(['is_active' => false]);

        $this->assertSame([], $pos->instance()->getExtraItemPresets());

        $discardRes = $pos->instance()->discardDraftInvoice($heldInvoice->id);
        $this->assertFalse($discardRes['success']);
        $this->assertSame(__('deletion.inactive_store_operation_not_allowed'), $discardRes['message']);

        $shipRes = $pos->instance()->createShippingDestination(['name' => 'Late Zone', 'cost' => 10]);
        $this->assertFalse($shipRes['success']);
        $this->assertSame(__('deletion.inactive_store_operation_not_allowed'), $shipRes['message']);

        $pos->call('processCheckout', [
            ['variant_id' => $variant->id, 'qty' => 1, 'price_type' => PriceType::Retail->value],
        ], ['payment_method' => PaymentMethod::Cash->value])
            ->assertNotified(__('pos.checkout_failed'));

        $pos->call('holdCart', [
            ['variant_id' => $variant->id, 'qty' => 1, 'price_type' => PriceType::Retail->value],
        ], ['payment_method' => PaymentMethod::Cash->value])
            ->assertNotified(__('pos.cart_hold_failed'));
    }

    public function test_forgot_password_blocks_inactive_users_companies_and_stores_while_allowing_active_users(): void
    {
        $inactiveUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'email' => 'inactive-user@example.com',
            'is_active' => false,
        ]);

        $inactiveCompany = Company::factory()->create(['is_active' => false]);
        $suspendedCompanyUser = User::factory()->create([
            'company_id' => $inactiveCompany->id,
            'store_id' => null,
            'email' => 'suspended-company@example.com',
            'is_active' => true,
        ]);

        $closedStoreUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'email' => 'closed-store-user@example.com',
            'is_active' => true,
        ]);
        $this->storeB->update(['is_active' => false]);

        $activeUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'email' => 'active-user@example.com',
            'is_active' => true,
        ]);

        // 1. Inactive user blocked on identifyUser() & zero OTPs generated
        $component = Livewire::test(ForgotPassword::class)
            ->set('data.email', $inactiveUser->email);
        try {
            $component->instance()->identifyUser();
            $this->fail('Expected ValidationException for inactive user.');
        } catch (ValidationException $e) {
            $this->assertSame(__('deletion.account_deactivated'), $e->errors()['data.email'][0]);
        }

        // 2. Inactive company user blocked
        $component->set('data.email', $suspendedCompanyUser->email);
        try {
            $component->instance()->identifyUser();
            $this->fail('Expected ValidationException for inactive company.');
        } catch (ValidationException $e) {
            $this->assertSame(__('app.suspended_msg'), $e->errors()['data.email'][0]);
        }

        // 3. Store-level user of closed store blocked
        $component->set('data.email', $closedStoreUser->email);
        try {
            $component->instance()->identifyUser();
            $this->fail('Expected ValidationException for closed store user.');
        } catch (ValidationException $e) {
            $this->assertSame(__('deletion.store_deactivated'), $e->errors()['data.email'][0]);
        }

        $this->assertDatabaseCount('otp_verifications', 0);

        // 4. Company-level user (store_id = null) of an active company succeeds even when one branch is closed
        $component->set('data.email', $this->companyAdmin->email);
        $component->instance()->identifyUser();
        $this->assertDatabaseHas('otp_verifications', ['identifier' => $this->companyAdmin->email]);

        // 5. Active user succeeds on identifyUser() and generates OTP
        $component->set('data.email', $activeUser->email);
        $component->instance()->identifyUser();
        $this->assertDatabaseHas('otp_verifications', ['identifier' => $activeUser->email]);

        // 5. If user is deactivated between OTP and resend/request, BOTH sendOtp() and request() block without issuing a new OTP or updating password
        $activeUser->update(['is_active' => false]);
        $oldHash = $activeUser->password;
        $otpCountBeforeResend = OtpVerification::query()->where('identifier', $activeUser->email)->count();

        $resendComponent = Livewire::test(ForgotPassword::class)
            ->set('data.email', $activeUser->email);

        try {
            $resendComponent->instance()->sendOtp();
            $this->fail('Expected ValidationException on sendOtp() after account deactivation.');
        } catch (ValidationException $e) {
            $this->assertSame(__('deletion.account_deactivated'), $e->errors()['data.email'][0]);
        }
        $this->assertSame($otpCountBeforeResend, OtpVerification::query()->where('identifier', $activeUser->email)->count());

        $resetComponent = Livewire::test(ForgotPassword::class)
            ->set('data.email', $activeUser->email)
            ->set('data.otp_code', '123456')
            ->set('data.password', 'NewSecretPassword123')
            ->set('data.password_confirmation', 'NewSecretPassword123');

        try {
            $resetComponent->instance()->request();
            $this->fail('Expected ValidationException on request() after account deactivation.');
        } catch (ValidationException $e) {
            $this->assertSame(__('deletion.account_deactivated'), $e->errors()['data.email'][0]);
        }
        $this->assertTrue(Hash::check('NewSecretPassword123', $activeUser->fresh()->password) === false);
        $this->assertSame($oldHash, $activeUser->fresh()->password);
    }

    public function test_sale_invoice_inline_create_option_modals_for_customer_and_shipping_destination(): void
    {
        $storeManager = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $storeManager->assignRole(Roles::STORE_MANAGER->value);

        // 1. Store Manager: inline customer createOptionForm hides is_active & creates active customer
        $this->actingAs($storeManager);
        $managerSale = Livewire::test(CreateSaleInvoice::class)
            ->mountFormComponentAction('customer_id', 'createOption');

        $customerModalSchema = $managerSale->instance()->getSchema($managerSale->instance()->getMountedActionSchemaName());
        $customerModalFields = $customerModalSchema->getFlatFields(withHidden: true);
        $this->assertTrue($customerModalFields['is_active']->isHidden());

        $managerSale->setFormComponentActionData([
            'name' => 'Inline Modal Customer',
            'phone' => '01001234567',
        ])
            ->callMountedFormComponentAction()
            ->assertHasNoFormComponentActionErrors();

        $createdCustomer = Customer::query()->where('name', 'Inline Modal Customer')->first();
        $this->assertNotNull($createdCustomer);
        $this->assertTrue((bool) $createdCustomer->is_active);
        $managerSale->assertSet('data.customer_id', $createdCustomer->id);

        // 2. Store Manager: inline shipping_destination_id createOptionForm inherits parent store_id
        $managerSale->callFormComponentAction('shipping_destination_id', 'createOption', data: [
            'name' => 'Inline Store A Zone',
            'cost' => 35,
            'is_active' => true,
        ])->assertHasNoFormComponentActionErrors();

        $createdDest = ShippingDestination::query()->where('name', 'Inline Store A Zone')->first();
        $this->assertNotNull($createdDest);
        $this->assertSame($this->storeA->id, (int) $createdDest->store_id);
        $managerSale->assertSet('data.shipping_destination_id', $createdDest->id);

        // 3. Mid-modal store closure halts cleanly with danger toast (no 500) and leaves DB untouched
        $this->storeA->update(['is_active' => false]);

        $managerSale->callFormComponentAction('shipping_destination_id', 'createOption', data: [
            'name' => 'Blocked Mid-Modal Zone',
            'cost' => 40,
            'is_active' => true,
        ])->assertNotified(__('app.operation_failed'));

        $this->assertDatabaseMissing('shipping_destinations', ['name' => 'Blocked Mid-Modal Zone']);

        // 4. Company Admin: selecting Store B then submitting shipping_destination_id createOptionForm inherits Store B
        $this->actingAs($this->companyAdmin);
        Livewire::test(CreateSaleInvoice::class)
            ->set('data.store_id', $this->storeB->id)
            ->callFormComponentAction('shipping_destination_id', 'createOption', data: [
                'name' => 'Inline Store B Zone',
                'cost' => 50,
                'is_active' => true,
            ])
            ->assertHasNoFormComponentActionErrors();

        $createdDestB = ShippingDestination::query()->where('name', 'Inline Store B Zone')->first();
        $this->assertNotNull($createdDestB);
        $this->assertSame($this->storeB->id, (int) $createdDestB->store_id);
    }

    public function test_stores_table_managers_badge_and_users_relation_manager_associate_action_enforce_active_status(): void
    {
        $activeManager = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name' => 'Active Branch Manager',
            'is_active' => true,
        ]);
        $activeManager->assignRole(Roles::STORE_MANAGER->value);

        $inactiveManager = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name' => 'Inactive Branch Manager',
            'is_active' => false,
        ]);
        $inactiveManager->assignRole(Roles::STORE_MANAGER->value);

        $this->actingAs($this->companyAdmin);

        // StoresTable::managers badge shows ONLY active store manager
        Livewire::test(ListStores::class)
            ->assertSee('Active Branch Manager')
            ->assertDontSee('Inactive Branch Manager');

        // UsersRelationManager::AssociateAction hidden when owner store is closed
        $this->storeB->update(['is_active' => false]);
        $usersRm = Livewire::test(UsersRelationManager::class, [
            'ownerRecord' => $this->storeB->fresh(),
            'pageClass' => EditStore::class,
        ]);
        $this->assertTrue($usersRm->instance()->getTable()->getAction('associate')->isHidden());
    }

    public function test_filter_by_store_fails_closed_on_null_and_dependent_store_selects_disable_until_store_selected(): void
    {
        $catA = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_en' => 'Store A Active Category',
            'name_ar' => 'فئة نشطة أ',
            'is_active' => true,
        ]);
        $catInactiveA = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_en' => 'Store A Inactive Category',
            'name_ar' => 'فئة غير نشطة أ',
            'is_active' => false,
        ]);
        $catB = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'name_en' => 'Store B Active Category',
            'name_ar' => 'فئة نشطة ب',
            'is_active' => true,
        ]);
        $destA = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name' => 'Store A Active Zone',
            'cost' => 25,
            'is_active' => true,
        ]);
        $destInactiveA = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name' => 'Store A Inactive Zone',
            'cost' => 30,
            'is_active' => false,
        ]);
        $destB = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'name' => 'Store B Active Zone',
            'cost' => 45,
            'is_active' => true,
        ]);

        // 1. Direct query-level fail-closed contract on filterByStore()
        $this->assertSame(0, ProductCategory::query()->filterByStore(null)->count());
        $this->assertSame(0, ProductCategory::query()->filterByStore(0)->count());
        $this->assertSame(0, ProductCategory::query()->filterByStore(null)->active($catA->id)->count());
        $storeACategoryIds = ProductCategory::query()->filterByStore($this->storeA->id)->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$catA->id, $catInactiveA->id], $storeACategoryIds);

        // 2. Company Admin before selecting a store: all 3 dependent selects are disabled with select_store_first UX
        $this->actingAs($this->companyAdmin);

        $productCreate = Livewire::test(ListProducts::class)->mountAction('create');
        $categoryField = $productCreate->instance()
            ->getSchema($productCreate->instance()->getMountedActionSchemaName())
            ->getFlatFields(withHidden: true)['category_id'];
        $this->assertTrue($categoryField->isDisabled());
        $this->assertSame([], $categoryField->getOptions());
        $this->assertSame(__('app.select_store_first'), $categoryField->getPlaceholder());
        $this->assertSame(__('app.select_store_first'), $this->fieldHelperText($categoryField));

        $productCatCreate = Livewire::test(ListProductCategories::class)->mountAction('create');
        $parentField = $productCatCreate->instance()
            ->getSchema($productCatCreate->instance()->getMountedActionSchemaName())
            ->getFlatFields(withHidden: true)['parent_id'];
        $this->assertTrue($parentField->isDisabled());
        $this->assertSame([], $parentField->getOptions());
        $this->assertSame(__('app.select_store_first'), $parentField->getPlaceholder());
        $this->assertSame(__('app.select_store_first'), $this->fieldHelperText($parentField));

        $saleCreate = Livewire::test(CreateSaleInvoice::class);
        $shippingField = $saleCreate->instance()->form->getFlatFields(withHidden: true)['shipping_destination_id'];
        $this->assertTrue($shippingField->isDisabled());
        $this->assertSame([], $shippingField->getOptions());
        $this->assertSame(__('app.select_store_first'), $shippingField->getPlaceholder());
        $this->assertSame(__('app.select_store_first'), $this->fieldHelperText($shippingField));

        // 3. Company Admin after selecting Store A: enabled, scoped to Store A active options, normal helper text
        $productCreate->set('mountedActions.0.data.store_id', $this->storeA->id);
        $categoryField = $productCreate->instance()
            ->getSchema($productCreate->instance()->getMountedActionSchemaName())
            ->getFlatFields(withHidden: true)['category_id'];
        $this->assertFalse($categoryField->isDisabled());
        $this->assertArrayHasKey($catA->id, $categoryField->getOptions());
        $this->assertArrayNotHasKey($catInactiveA->id, $categoryField->getOptions());
        $this->assertArrayNotHasKey($catB->id, $categoryField->getOptions());
        $this->assertSame(__('product_category.category_helper'), $this->fieldHelperText($categoryField));

        $productCatCreate->set('mountedActions.0.data.store_id', $this->storeA->id);
        $parentField = $productCatCreate->instance()
            ->getSchema($productCatCreate->instance()->getMountedActionSchemaName())
            ->getFlatFields(withHidden: true)['parent_id'];
        $this->assertFalse($parentField->isDisabled());
        $this->assertArrayHasKey($catA->id, $parentField->getOptions());
        $this->assertArrayNotHasKey($catInactiveA->id, $parentField->getOptions());
        $this->assertArrayNotHasKey($catB->id, $parentField->getOptions());
        $this->assertSame(__('product_category.no_parent_category'), $parentField->getPlaceholder());
        $this->assertSame(__('product_category.parent_category_helper'), $this->fieldHelperText($parentField));

        $saleCreate->set('data.store_id', $this->storeA->id);
        $shippingField = $saleCreate->instance()->form->getFlatFields(withHidden: true)['shipping_destination_id'];
        $this->assertFalse($shippingField->isDisabled());
        $this->assertArrayHasKey($destA->id, $shippingField->getOptions());
        $this->assertArrayNotHasKey($destInactiveA->id, $shippingField->getOptions());
        $this->assertArrayNotHasKey($destB->id, $shippingField->getOptions());
        $this->assertSame(__('shipping.destination_helper'), $this->fieldHelperText($shippingField));

        // 4. Store Manager: immediately enabled with Store A active options and normal helper text
        $storeManager = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $storeManager->assignRole(Roles::STORE_MANAGER->value);
        $this->actingAs($storeManager);

        $mgrProductCreate = Livewire::test(ListProducts::class)->mountAction('create');
        $mgrCategoryField = $mgrProductCreate->instance()
            ->getSchema($mgrProductCreate->instance()->getMountedActionSchemaName())
            ->getFlatFields(withHidden: true)['category_id'];
        $this->assertFalse($mgrCategoryField->isDisabled());
        $this->assertArrayHasKey($catA->id, $mgrCategoryField->getOptions());
        $this->assertArrayNotHasKey($catInactiveA->id, $mgrCategoryField->getOptions());
        $this->assertArrayNotHasKey($catB->id, $mgrCategoryField->getOptions());
        $this->assertSame(__('product_category.category_helper'), $this->fieldHelperText($mgrCategoryField));

        $mgrProductCatCreate = Livewire::test(ListProductCategories::class)->mountAction('create');
        $mgrParentField = $mgrProductCatCreate->instance()
            ->getSchema($mgrProductCatCreate->instance()->getMountedActionSchemaName())
            ->getFlatFields(withHidden: true)['parent_id'];
        $this->assertFalse($mgrParentField->isDisabled());
        $this->assertArrayHasKey($catA->id, $mgrParentField->getOptions());
        $this->assertArrayNotHasKey($catInactiveA->id, $mgrParentField->getOptions());
        $this->assertArrayNotHasKey($catB->id, $mgrParentField->getOptions());
        $this->assertSame(__('product_category.no_parent_category'), $mgrParentField->getPlaceholder());
        $this->assertSame(__('product_category.parent_category_helper'), $this->fieldHelperText($mgrParentField));

        $mgrSaleCreate = Livewire::test(CreateSaleInvoice::class);
        $mgrShippingField = $mgrSaleCreate->instance()->form->getFlatFields(withHidden: true)['shipping_destination_id'];
        $this->assertFalse($mgrShippingField->isDisabled());
        $this->assertArrayHasKey($destA->id, $mgrShippingField->getOptions());
        $this->assertArrayNotHasKey($destInactiveA->id, $mgrShippingField->getOptions());
        $this->assertArrayNotHasKey($destB->id, $mgrShippingField->getOptions());
        $this->assertSame(__('shipping.destination_helper'), $this->fieldHelperText($mgrShippingField));
    }

    private function fieldHelperText(Field $field): ?string
    {
        $components = $field->getChildSchema($field::BELOW_CONTENT_SCHEMA_KEY)?->getComponents() ?? [];
        $textComponent = $components[0] ?? null;

        return $textComponent instanceof Text ? $textComponent->getContent() : null;
    }
}
