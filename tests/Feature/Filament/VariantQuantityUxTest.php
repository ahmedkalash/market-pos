<?php

namespace Tests\Feature\Filament;

use App\Enums\AdjustmentReason;
use App\Enums\MovementDirection;
use App\Enums\MovementType;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\UnitOfMeasure;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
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
}
