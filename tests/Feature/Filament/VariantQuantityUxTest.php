<?php

namespace Tests\Feature\Filament;

use App\Enums\AdjustmentReason;
use App\Enums\MovementDirection;
use App\Enums\MovementType;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\RelationManagers\VariantsRelationManager;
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
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class VariantQuantityUxTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $store;

    private Product $product;

    private UnitOfMeasure $uom;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        setPermissionsTeamId($this->company->id);

        $this->store = Store::factory()->create([
            'company_id' => $this->company->id,
            'is_active' => true,
        ]);

        $this->product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $this->uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function createUserWithPermissions(array $permissions): User
    {
        setPermissionsTeamId($this->company->id);

        $user = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);

        $user->givePermissionTo($permissions);

        return $user;
    }

    public function test_create_modal_displays_opening_stock_ux_and_records_opening_stock_movement(): void
    {
        config()->set('app.bilingual_enabled', true);
        app()->setLocale('en');
        $user = $this->createUserWithPermissions(['create_product', 'update_product', 'adjust_stock']);

        Livewire::actingAs($user)
            ->test(VariantsRelationManager::class, [
                'ownerRecord' => $this->product,
                'pageClass' => EditProduct::class,
            ])
            ->mountAction(TestAction::make('create')->table())
            ->assertActionMounted(TestAction::make('create')->table())
            ->assertMountedActionModalSee(__('product.opening_stock_quantity'))
            ->assertMountedActionModalSee(__('product.quantity_create_helper'))
            ->assertMountedActionModalDontSee(__('product.quantity_locked_hint'))
            ->assertMountedActionModalDontSee(__('product.quantity_edit_helper'))
            ->fillForm([
                'name_en' => 'Opening Stock Variant',
                'name_ar' => 'نوع برصيد افتتاحي',
                'uom_id' => $this->uom->id,
                'quantity' => 15,
                'purchase_price' => 50,
                'retail_price' => 80,
                'barcodes' => [],
                'variant_attributes' => [],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $variant = ProductVariant::query()
            ->where('product_id', $this->product->id)
            ->where('name_en', 'Opening Stock Variant')
            ->firstOrFail();

        $this->assertEquals(15.0, (float) $variant->quantity);

        $this->assertDatabaseHas('inventory_movements', [
            'variant_id' => $variant->id,
            'store_id' => $this->store->id,
            'user_id' => $user->id,
            'type' => MovementType::OpeningStock->value,
            'direction' => MovementDirection::In->value,
            'reason' => AdjustmentReason::OpeningStock->value,
            'quantity' => 15.0,
        ]);
    }

    public function test_edit_modal_for_user_with_adjust_stock_shows_locked_ux_and_preserves_concurrent_quantity_changes(): void
    {
        app()->setLocale('en');
        $user = $this->createUserWithPermissions(['update_product', 'adjust_stock']);

        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->product->id,
            'uom_id' => $this->uom->id,
            'quantity' => 95,
            'retail_price' => 100,
            'purchase_price' => 60,
        ]);

        $component = Livewire::actingAs($user)
            ->test(VariantsRelationManager::class, [
                'ownerRecord' => $this->product,
                'pageClass' => EditProduct::class,
            ])
            ->mountAction(TestAction::make('edit')->table($variant))
            ->assertActionMounted(TestAction::make('edit')->table($variant))
            ->assertMountedActionModalSee(__('product.current_quantity'))
            ->assertMountedActionModalSee(__('product.quantity_locked_hint'))
            ->assertMountedActionModalSee(__('product.quantity_edit_helper'))
            ->assertMountedActionModalSeeHtml(__('product.quantity_locked_tooltip'))
            ->assertMountedActionModalDontSee(__('product.quantity_edit_no_permission_helper'))
            ->assertMountedActionModalDontSee(__('product.quantity_create_helper'));

        // Simulate a concurrent POS sale reducing stock while the edit modal is open
        ProductVariant::query()->whereKey($variant->id)->update(['quantity' => 90]);

        $component
            ->fillForm([
                'retail_price' => 120,
                'quantity' => 999, // Attempt to tamper with disabled/non-dehydrated field
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $variant->refresh();
        $this->assertEquals(120.0, (float) $variant->retail_price);
        $this->assertEquals(90.0, (float) $variant->quantity);
    }

    public function test_edit_modal_for_user_without_adjust_stock_displays_no_permission_helper(): void
    {
        app()->setLocale('en');
        $user = $this->createUserWithPermissions(['update_product']);

        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->product->id,
            'uom_id' => $this->uom->id,
            'quantity' => 42,
        ]);

        Livewire::actingAs($user)
            ->test(VariantsRelationManager::class, [
                'ownerRecord' => $this->product,
                'pageClass' => EditProduct::class,
            ])
            ->mountAction(TestAction::make('edit')->table($variant))
            ->assertActionMounted(TestAction::make('edit')->table($variant))
            ->assertMountedActionModalSee(__('product.current_quantity'))
            ->assertMountedActionModalSee(__('product.quantity_locked_hint'))
            ->assertMountedActionModalSee(__('product.quantity_edit_no_permission_helper'))
            ->assertMountedActionModalDontSee(__('product.quantity_edit_helper'));
    }

    public function test_edit_modal_displays_arabic_translations_without_raw_keys(): void
    {
        app()->setLocale('ar');
        $user = $this->createUserWithPermissions(['update_product', 'adjust_stock']);

        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->product->id,
            'uom_id' => $this->uom->id,
            'quantity' => 95,
        ]);

        $label = __('product.current_quantity');
        $hint = __('product.quantity_locked_hint');
        $tooltip = __('product.quantity_locked_tooltip');
        $helper = __('product.quantity_edit_helper');

        $this->assertNotSame('product.current_quantity', $label);
        $this->assertNotSame('product.quantity_locked_hint', $hint);
        $this->assertNotSame('product.quantity_locked_tooltip', $tooltip);
        $this->assertNotSame('product.quantity_edit_helper', $helper);

        Livewire::actingAs($user)
            ->test(VariantsRelationManager::class, [
                'ownerRecord' => $this->product,
                'pageClass' => EditProduct::class,
            ])
            ->mountAction(TestAction::make('edit')->table($variant))
            ->assertActionMounted(TestAction::make('edit')->table($variant))
            ->assertMountedActionModalSee($label)
            ->assertMountedActionModalSee($hint)
            ->assertMountedActionModalSee($helper)
            ->assertMountedActionModalSeeHtml(trim((string) json_encode($tooltip), '"'));

        $userWithoutAdjust = $this->createUserWithPermissions(['update_product']);
        $noPermHelper = __('product.quantity_edit_no_permission_helper');
        $this->assertNotSame('product.quantity_edit_no_permission_helper', $noPermHelper);

        Livewire::actingAs($userWithoutAdjust)
            ->test(VariantsRelationManager::class, [
                'ownerRecord' => $this->product,
                'pageClass' => EditProduct::class,
            ])
            ->mountAction(TestAction::make('edit')->table($variant))
            ->assertActionMounted(TestAction::make('edit')->table($variant))
            ->assertMountedActionModalSee($noPermHelper);
    }

    public function test_barcode_is_normalized_before_unique_validation_and_on_save(): void
    {
        app()->setLocale('en');
        $user = $this->createUserWithPermissions(['create_product', 'update_product']);
        $undoRepeaterFake = Repeater::fake();

        try {
            // 1. Creating a variant with Arabic-Indic digits & scanner whitespace persists normalized ASCII
            Livewire::actingAs($user)
                ->test(VariantsRelationManager::class, [
                    'ownerRecord' => $this->product,
                    'pageClass' => EditProduct::class,
                ])
                ->mountAction(TestAction::make('create')->table())
                ->fillForm([
                    'name_en' => 'Arabic Barcode Variant',
                    'name_ar' => 'متغير باركود عربي',
                    'uom_id' => $this->uom->id,
                    'quantity' => 5,
                    'purchase_price' => 10,
                    'retail_price' => 20,
                    'barcodes' => [
                        ['barcode' => "  ٦٢٨١٠٠١٢٣٤٥٦٧\r\n"],
                    ],
                    'variant_attributes' => [],
                ])
                ->callMountedAction()
                ->assertHasNoActionErrors();

            $this->assertDatabaseHas('product_barcodes', [
                'barcode' => '6281001234567',
            ]);

            // 2. Attempting to add the same barcode using Arabic-Indic digits on another variant fails unique validation
            Livewire::actingAs($user)
                ->test(VariantsRelationManager::class, [
                    'ownerRecord' => $this->product,
                    'pageClass' => EditProduct::class,
                ])
                ->mountAction(TestAction::make('create')->table())
                ->fillForm([
                    'name_en' => 'Duplicate Arabic Barcode Variant',
                    'name_ar' => 'متغير مكرر',
                    'uom_id' => $this->uom->id,
                    'quantity' => 5,
                    'purchase_price' => 10,
                    'retail_price' => 20,
                    'barcodes' => [
                        ['barcode' => '٦٢٨١٠٠١٢٣٤٥٦٧'],
                    ],
                    'variant_attributes' => [],
                ])
                ->callMountedAction()
                ->assertHasActionErrors(['barcodes.0.barcode' => 'unique']);
        } finally {
            $undoRepeaterFake();
        }

        // 3. Direct model creation also normalizes via ProductBarcode mutator
        $secondVariant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->product->id,
            'uom_id' => $this->uom->id,
        ]);

        $directBarcode = ProductBarcode::create([
            'product_variant_id' => $secondVariant->id,
            'barcode' => "\tSKU-٦٢٨-A\r\n",
        ]);

        $this->assertSame('SKU-628-A', $directBarcode->barcode);
        $this->assertDatabaseHas('product_barcodes', [
            'id' => $directBarcode->id,
            'barcode' => 'SKU-628-A',
        ]);
    }

    public function test_store_scoped_barcode_uniqueness_allows_cross_store_and_cross_company_sharing_while_blocking_same_store_duplicates(): void
    {
        app()->setLocale('en');
        setPermissionsTeamId($this->company->id);

        /** @var User $companyAdmin */
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $companyAdmin->givePermissionTo(['create_product', 'update_product']);

        $storeB = Store::factory()->create([
            'company_id' => $this->company->id,
            'is_active' => true,
        ]);
        $uomB = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
        ]);
        $productB = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
            'category_id' => ProductCategory::factory()->create([
                'company_id' => $this->company->id,
                'store_id' => $storeB->id,
            ])->id,
            'tax_class_id' => $this->product->tax_class_id,
        ]);

        $companyB = Company::factory()->create(['is_active' => true]);
        $storeC = Store::factory()->create(['company_id' => $companyB->id, 'is_active' => true]);
        $uomC = UnitOfMeasure::factory()->create(['company_id' => $companyB->id, 'store_id' => $storeC->id]);
        $productC = Product::factory()->create([
            'company_id' => $companyB->id,
            'store_id' => $storeC->id,
            'category_id' => ProductCategory::factory()->create([
                'company_id' => $companyB->id,
                'store_id' => $storeC->id,
            ])->id,
            'tax_class_id' => TaxClass::factory()->create(['company_id' => $companyB->id])->id,
        ]);
        setPermissionsTeamId($companyB->id);
        $companyBAdmin = User::factory()->create([
            'company_id' => $companyB->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $companyBAdmin->givePermissionTo(['create_product', 'update_product']);

        $sharedBarcode = '6281007777777';
        $undoRepeaterFake = Repeater::fake();

        try {
            // 1. Company Admin saves barcode in Store A (store_id auto-populated from parent product/variant)
            setPermissionsTeamId($this->company->id);
            Livewire::actingAs($companyAdmin)
                ->test(VariantsRelationManager::class, [
                    'ownerRecord' => $this->product,
                    'pageClass' => EditProduct::class,
                ])
                ->mountAction(TestAction::make('create')->table())
                ->fillForm([
                    'name_en' => 'Store A Shared Variant',
                    'name_ar' => 'متغير فرع أ',
                    'uom_id' => $this->uom->id,
                    'quantity' => 5,
                    'purchase_price' => 10,
                    'retail_price' => 20,
                    'barcodes' => [['barcode' => $sharedBarcode]],
                    'variant_attributes' => [],
                ])
                ->callMountedAction()
                ->assertHasNoActionErrors();

            $this->assertDatabaseHas('product_barcodes', [
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'barcode' => $sharedBarcode,
            ]);

            // 2. Same Company Admin saves the SAME barcode (with Arabic digits) in Store B
            Livewire::actingAs($companyAdmin)
                ->test(VariantsRelationManager::class, [
                    'ownerRecord' => $productB,
                    'pageClass' => EditProduct::class,
                ])
                ->mountAction(TestAction::make('create')->table())
                ->fillForm([
                    'name_en' => 'Store B Shared Variant',
                    'name_ar' => 'متغير فرع ب',
                    'uom_id' => $uomB->id,
                    'quantity' => 8,
                    'purchase_price' => 10,
                    'retail_price' => 22,
                    'barcodes' => [['barcode' => '٦٢٨١٠٠٧٧٧٧٧٧٧']],
                    'variant_attributes' => [],
                ])
                ->callMountedAction()
                ->assertHasNoActionErrors();

            $this->assertDatabaseHas('product_barcodes', [
                'company_id' => $this->company->id,
                'store_id' => $storeB->id,
                'barcode' => $sharedBarcode,
            ]);

            // 3. Company B saves the SAME barcode in Store C
            setPermissionsTeamId($companyB->id);
            Livewire::actingAs($companyBAdmin)
                ->test(VariantsRelationManager::class, [
                    'ownerRecord' => $productC,
                    'pageClass' => EditProduct::class,
                ])
                ->mountAction(TestAction::make('create')->table())
                ->fillForm([
                    'name_en' => 'Company B Shared Variant',
                    'name_ar' => 'متغير شركة ب',
                    'uom_id' => $uomC->id,
                    'quantity' => 12,
                    'purchase_price' => 10,
                    'retail_price' => 25,
                    'barcodes' => [['barcode' => $sharedBarcode]],
                    'variant_attributes' => [],
                ])
                ->callMountedAction()
                ->assertHasNoActionErrors();

            $this->assertDatabaseHas('product_barcodes', [
                'company_id' => $companyB->id,
                'store_id' => $storeC->id,
                'barcode' => $sharedBarcode,
            ]);

            // 4. Attempting to reuse the same barcode on another variant inside Store A fails unique validation
            setPermissionsTeamId($this->company->id);
            Livewire::actingAs($companyAdmin)
                ->test(VariantsRelationManager::class, [
                    'ownerRecord' => $this->product,
                    'pageClass' => EditProduct::class,
                ])
                ->mountAction(TestAction::make('create')->table())
                ->fillForm([
                    'name_en' => 'Store A Duplicate Variant',
                    'name_ar' => 'متغير مكرر فرع أ',
                    'uom_id' => $this->uom->id,
                    'quantity' => 5,
                    'purchase_price' => 10,
                    'retail_price' => 20,
                    'barcodes' => [['barcode' => $sharedBarcode]],
                    'variant_attributes' => [],
                ])
                ->callMountedAction()
                ->assertHasActionErrors(['barcodes.0.barcode' => 'unique']);

            // 5. Duplicate normalized barcode inside the same Repeater fails distinct validation
            Livewire::actingAs($companyAdmin)
                ->test(VariantsRelationManager::class, [
                    'ownerRecord' => $this->product,
                    'pageClass' => EditProduct::class,
                ])
                ->mountAction(TestAction::make('create')->table())
                ->fillForm([
                    'name_en' => 'Same Repeater Duplicate',
                    'name_ar' => 'تكرار نفس النموذج',
                    'uom_id' => $this->uom->id,
                    'quantity' => 5,
                    'purchase_price' => 10,
                    'retail_price' => 20,
                    'barcodes' => [
                        ['barcode' => '6281008888881'],
                        ['barcode' => '٦٢٨١٠٠٨٨٨٨٨٨١'],
                    ],
                    'variant_attributes' => [],
                ])
                ->callMountedAction()
                ->assertHasActionErrors(['barcodes.0.barcode', 'barcodes.1.barcode']);
        } finally {
            $undoRepeaterFake();
        }
    }
}
