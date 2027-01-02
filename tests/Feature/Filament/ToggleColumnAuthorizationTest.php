<?php

namespace Tests\Feature\Filament;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\Roles;
use App\Filament\Resources\Brands\Pages\ManageBrands;
use App\Filament\Resources\Customers\Pages\ManageCustomers;
use App\Filament\Resources\InvoiceExtraItemPresets\Pages\ListInvoiceExtraItemPresets;
use App\Filament\Resources\ProductCategories\Pages\ListProductCategories;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Filament\Resources\ShippingDestinations\Pages\ManageShippingDestinations;
use App\Filament\Resources\Vendors\Pages\ListVendors;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InvoiceExtraItemPreset;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ToggleColumnAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Store $store;

    protected User $companyAdmin;

    protected User $manager;

    protected User $cashier;

    protected User $readOnlyViewer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        setPermissionsTeamId($this->company->id);

        $this->store = Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);

        $this->companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->companyAdmin->assignRole(Roles::COMPANY_ADMIN->value);

        $this->manager = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->manager->assignRole(Roles::STORE_MANAGER->value);

        $this->cashier = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->cashier->assignRole(Roles::CASHIER->value);

        $viewerRole = Role::create([
            'name' => 'catalog_viewer',
            'company_id' => $this->company->id,
            'guard_name' => 'web',
        ]);
        $viewerRole->syncPermissions([
            'view_any_brand',
            'view_any_product_category',
            'view_any_product',
            'view_product',
            'view_any_invoice_extra_item_preset',
            'view_any_shipping_destination',
        ]);

        $this->readOnlyViewer = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->readOnlyViewer->assignRole($viewerRole);
    }

    public function test_brand_toggle_column_enforces_update_brand_permission(): void
    {
        $brand = Brand::create([
            'company_id' => $this->company->id,
            'name_en' => 'Samsung',
            'name_ar' => 'سامسونج',
            'is_active' => true,
        ]);

        // Cashier only has view_any_brand -> ToggleColumn must be disabled & reject updates
        $this->actingAs($this->cashier);
        $cashierComponent = Livewire::test(ManageBrands::class);
        $this->assertTrue($cashierComponent->instance()->getTable()->getColumn('is_active')->isDisabled());
        $cashierComponent->call('updateTableColumnState', 'is_active', (string) $brand->getKey(), false);
        $this->assertTrue((bool) $brand->fresh()->is_active);

        // Store Manager has update_brand, but Brand is_active toggling is restricted to Company-Level users only
        $this->actingAs($this->manager);
        $managerComponent = Livewire::test(ManageBrands::class);
        $this->assertTrue($managerComponent->instance()->getTable()->getColumn('is_active')->isDisabled());
        $managerComponent->call('updateTableColumnState', 'is_active', (string) $brand->getKey(), false);
        $this->assertTrue((bool) $brand->fresh()->is_active);

        // Company Admin (company-level + update_brand) -> ToggleColumn enabled & updates DB
        $this->actingAs($this->companyAdmin);
        $adminComponent = Livewire::test(ManageBrands::class);
        $this->assertFalse($adminComponent->instance()->getTable()->getColumn('is_active')->isDisabled());
        $adminComponent->call('updateTableColumnState', 'is_active', (string) $brand->getKey(), false);
        $this->assertFalse((bool) $brand->fresh()->is_active);
    }

    public function test_product_category_toggle_column_enforces_update_product_category_permission(): void
    {
        $category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);

        $this->actingAs($this->cashier);
        $cashierComponent = Livewire::test(ListProductCategories::class);
        $this->assertTrue($cashierComponent->instance()->getTable()->getColumn('is_active')->isDisabled());
        $cashierComponent->call('updateTableColumnState', 'is_active', (string) $category->getKey(), false);
        $this->assertTrue((bool) $category->fresh()->is_active);

        $this->actingAs($this->manager);
        $managerComponent = Livewire::test(ListProductCategories::class);
        $this->assertFalse($managerComponent->instance()->getTable()->getColumn('is_active')->isDisabled());
        $managerComponent->call('updateTableColumnState', 'is_active', (string) $category->getKey(), false);
        $this->assertFalse((bool) $category->fresh()->is_active);
    }

    public function test_product_and_variants_toggle_columns_enforce_update_product_permission(): void
    {
        $category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $taxClass = TaxClass::factory()->create(['company_id' => $this->company->id]);
        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'category_id' => $category->id,
            'tax_class_id' => $taxClass->id,
            'is_active' => true,
        ]);

        $variant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'is_active' => true,
            'retail_is_price_negotiable' => false,
            'wholesale_is_price_negotiable' => false,
            'wholesale_enabled' => false,
        ]);

        // Cashier lacks update_product -> ProductsTable ToggleColumn disabled & ignored
        $this->actingAs($this->cashier);
        $cashierProducts = Livewire::test(ListProducts::class);
        $this->assertTrue($cashierProducts->instance()->getTable()->getColumn('is_active')->isDisabled());
        $cashierProducts->call('updateTableColumnState', 'is_active', (string) $product->getKey(), false);
        $this->assertTrue((bool) $product->fresh()->is_active);

        // Read-only viewer lacks update_product -> all 4 VariantsRelationManager ToggleColumns disabled
        $this->actingAs($this->readOnlyViewer);
        $viewerVariants = Livewire::test(VariantsRelationManager::class, [
            'ownerRecord' => $product,
            'pageClass' => EditProduct::class,
        ]);
        foreach (['retail_is_price_negotiable', 'wholesale_is_price_negotiable', 'wholesale_enabled', 'is_active'] as $column) {
            $this->assertTrue($viewerVariants->instance()->getTable()->getColumn($column)->isDisabled());
        }
        $viewerVariants->call('updateTableColumnState', 'is_active', (string) $variant->getKey(), false);
        $this->assertTrue((bool) $variant->fresh()->is_active);

        // Manager has update_product -> enabled & updates DB
        $this->actingAs($this->manager);
        $managerProducts = Livewire::test(ListProducts::class);
        $this->assertFalse($managerProducts->instance()->getTable()->getColumn('is_active')->isDisabled());
        $managerProducts->call('updateTableColumnState', 'is_active', (string) $product->getKey(), false);
        $this->assertFalse((bool) $product->fresh()->is_active);

        $managerVariants = Livewire::test(VariantsRelationManager::class, [
            'ownerRecord' => $product,
            'pageClass' => EditProduct::class,
        ]);
        foreach (['retail_is_price_negotiable', 'wholesale_is_price_negotiable', 'wholesale_enabled', 'is_active'] as $column) {
            $this->assertFalse($managerVariants->instance()->getTable()->getColumn($column)->isDisabled());
        }
        $managerVariants->call('updateTableColumnState', 'is_active', (string) $variant->getKey(), false);
        $this->assertFalse((bool) $variant->fresh()->is_active);
    }

    public function test_invoice_extra_item_preset_and_shipping_destination_toggle_columns_enforce_update_permissions(): void
    {
        $preset = InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);

        $destination = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name' => 'Dokki',
            'cost' => 20.00,
            'is_active' => true,
        ]);

        // Read-only viewer cannot toggle either resource's is_active
        $this->actingAs($this->readOnlyViewer);

        $viewerPresets = Livewire::test(ListInvoiceExtraItemPresets::class);
        $this->assertTrue($viewerPresets->instance()->getTable()->getColumn('is_active')->isDisabled());
        $viewerPresets->call('updateTableColumnState', 'is_active', (string) $preset->getKey(), false);
        $this->assertTrue((bool) $preset->fresh()->is_active);

        $viewerDestinations = Livewire::test(ManageShippingDestinations::class);
        $this->assertTrue($viewerDestinations->instance()->getTable()->getColumn('is_active')->isDisabled());
        $viewerDestinations->call('updateTableColumnState', 'is_active', (string) $destination->getKey(), false);
        $this->assertTrue((bool) $destination->fresh()->is_active);

        // Manager can toggle ShippingDestination; Company Admin can toggle InvoiceExtraItemPreset
        $this->actingAs($this->manager);
        $managerDestinations = Livewire::test(ManageShippingDestinations::class);
        $this->assertFalse($managerDestinations->instance()->getTable()->getColumn('is_active')->isDisabled());
        $managerDestinations->call('updateTableColumnState', 'is_active', (string) $destination->getKey(), false);
        $this->assertFalse((bool) $destination->fresh()->is_active);

        $admin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $admin->assignRole(Roles::COMPANY_ADMIN->value);

        $this->actingAs($admin);
        $adminPresets = Livewire::test(ListInvoiceExtraItemPresets::class);
        $this->assertFalse($adminPresets->instance()->getTable()->getColumn('is_active')->isDisabled());
        $adminPresets->call('updateTableColumnState', 'is_active', (string) $preset->getKey(), false);
        $this->assertFalse((bool) $preset->fresh()->is_active);
    }

    public function test_customer_and_vendor_safe_active_toggle_columns_enforce_company_level_and_update_permissions(): void
    {
        $customer = Customer::factory()->create([
            'company_id' => $this->company->id,
            'is_active' => true,
        ]);

        $vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Global Supplier',
            'is_active' => true,
        ]);

        // Store Manager has update_customer / update_vendor, but Option A+ locks is_active toggling to Company-Level
        $this->actingAs($this->manager);

        $managerCustomers = Livewire::test(ManageCustomers::class);
        $this->assertTrue($managerCustomers->instance()->getTable()->getColumn('is_active')->isDisabled());
        $managerCustomers->call('updateTableColumnState', 'is_active', (string) $customer->getKey(), false);
        $this->assertTrue((bool) $customer->fresh()->is_active);

        $managerVendors = Livewire::test(ListVendors::class);
        $this->assertTrue($managerVendors->instance()->getTable()->getColumn('is_active')->isDisabled());
        $managerVendors->call('updateTableColumnState', 'is_active', (string) $vendor->getKey(), false);
        $this->assertTrue((bool) $vendor->fresh()->is_active);

        // Company Admin can toggle both cleanly
        $this->actingAs($this->companyAdmin);

        $adminCustomers = Livewire::test(ManageCustomers::class);
        $this->assertFalse($adminCustomers->instance()->getTable()->getColumn('is_active')->isDisabled());
        $adminCustomers->call('updateTableColumnState', 'is_active', (string) $customer->getKey(), false);
        $this->assertFalse((bool) $customer->fresh()->is_active);

        $adminVendors = Livewire::test(ListVendors::class);
        $this->assertFalse($adminVendors->instance()->getTable()->getColumn('is_active')->isDisabled());
        $adminVendors->call('updateTableColumnState', 'is_active', (string) $vendor->getKey(), false);
        $this->assertFalse((bool) $vendor->fresh()->is_active);
    }
}
