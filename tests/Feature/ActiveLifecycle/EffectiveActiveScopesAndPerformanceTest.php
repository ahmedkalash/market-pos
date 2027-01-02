<?php

namespace Tests\Feature\ActiveLifecycle;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\BarcodeScanStatus;
use App\Enums\Roles;
use App\Filament\Pages\PosTerminal;
use App\Filament\Resources\InvoiceExtraItemPresets\Pages\ListInvoiceExtraItemPresets;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Filament\Resources\PurchaseInvoices\Pages\ListPurchaseInvoices;
use App\Filament\Resources\SaleInvoices\Pages\ListSaleInvoices;
use App\Filament\Resources\ShippingDestinations\Pages\ManageShippingDestinations;
use App\Filament\Resources\Stores\Pages\ListStores;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InvoiceExtraItemPreset;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\SaleInvoice;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Vendor;
use App\Services\BarcodeLookupService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class EffectiveActiveScopesAndPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $activeStore;

    private Store $closedStore;

    private User $companyAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        setPermissionsTeamId($this->company->id);

        $this->activeStore = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_en' => 'Downtown Branch',
            'name_ar' => 'فرع وسط البلد',
            'is_active' => true,
        ]);

        // Create second store active first so we can seed records cleanly, then close it
        $this->closedStore = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_en' => 'Closed Mall Branch',
            'name_ar' => 'فرع المول المغلق',
            'is_active' => true,
        ]);

        $this->companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->companyAdmin->assignRole(Roles::COMPANY_ADMIN->value);
    }

    public function test_effectively_active_scope_with_and_without_include_id_across_all_models(): void
    {
        $uomActive = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id]);
        $uomClosed = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id]);

        // Categories (created before products so ProductFactory does not auto-create extra categories)
        $activeCategory = ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'is_active' => true]);
        $inactiveCategory = ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'is_active' => false]);
        $closedCategory = ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id, 'is_active' => true]);

        // Products & Variants
        $activeProduct = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'category_id' => $activeCategory->id, 'is_active' => true]);
        $inactiveProduct = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'category_id' => $activeCategory->id, 'is_active' => false]);
        $closedStoreProduct = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id, 'category_id' => $closedCategory->id, 'is_active' => true]);

        $variantActiveAll = ProductVariant::factory()->withStock(10)->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'product_id' => $activeProduct->id, 'uom_id' => $uomActive->id, 'is_active' => true]);
        $variantInactiveSelf = ProductVariant::factory()->withStock(10)->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'product_id' => $activeProduct->id, 'uom_id' => $uomActive->id, 'is_active' => false]);
        $variantInactiveParent = ProductVariant::factory()->withStock(10)->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'product_id' => $inactiveProduct->id, 'uom_id' => $uomActive->id, 'is_active' => true]);
        $variantClosedStore = ProductVariant::factory()->withStock(10)->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id, 'product_id' => $closedStoreProduct->id, 'uom_id' => $uomClosed->id, 'is_active' => true]);

        // Shipping destinations
        $activeDest = ShippingDestination::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'name' => 'Zone A', 'is_active' => true]);
        $inactiveDest = ShippingDestination::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'name' => 'Zone B', 'is_active' => false]);
        $closedDest = ShippingDestination::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id, 'name' => 'Zone C', 'is_active' => true]);

        // Presets
        $activePreset = InvoiceExtraItemPreset::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'is_active' => true]);
        $inactivePreset = InvoiceExtraItemPreset::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'is_active' => false]);
        $closedPreset = InvoiceExtraItemPreset::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id, 'is_active' => true]);

        // Users
        $activeStoreUser = User::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'is_active' => true]);
        $inactiveStoreUser = User::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'is_active' => false]);
        $closedStoreUser = User::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id, 'is_active' => true]);
        $inactiveCompanyUser = User::factory()->create(['company_id' => $this->company->id, 'store_id' => null, 'is_active' => false]);

        // 1-level shared entities
        $activeBrand = Brand::create(['company_id' => $this->company->id, 'name_en' => 'Sony', 'name_ar' => 'سوني', 'is_active' => true]);
        $inactiveBrand = Brand::create(['company_id' => $this->company->id, 'name_en' => 'OldBrand', 'name_ar' => 'قديم', 'is_active' => false]);
        $activeCustomer = Customer::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);
        $inactiveCustomer = Customer::factory()->create(['company_id' => $this->company->id, 'is_active' => false]);
        $activeVendor = Vendor::create(['company_id' => $this->company->id, 'name' => 'Active Vendor', 'is_active' => true]);
        $inactiveVendor = Vendor::create(['company_id' => $this->company->id, 'name' => 'Inactive Vendor', 'is_active' => false]);

        // Now close $closedStore without touching any child is_active column
        $this->closedStore->update(['is_active' => false]);

        // Verify raw is_active flags were NOT mutated (lossless deactivation)
        $this->assertTrue((bool) $closedStoreProduct->fresh()->is_active);
        $this->assertTrue((bool) $variantClosedStore->fresh()->is_active);
        $this->assertTrue((bool) $closedCategory->fresh()->is_active);
        $this->assertTrue((bool) $closedDest->fresh()->is_active);
        $this->assertTrue((bool) $closedPreset->fresh()->is_active);
        $this->assertTrue((bool) $closedStoreUser->fresh()->is_active);

        // 3-level ProductVariant
        $this->assertEqualsCanonicalizing([$variantActiveAll->id], ProductVariant::query()->effectivelyActive()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$variantActiveAll->id, $variantClosedStore->id], ProductVariant::query()->effectivelyActive($variantClosedStore->id)->pluck('id')->all());

        // 2-level Product
        $this->assertEqualsCanonicalizing([$activeProduct->id], Product::query()->effectivelyActive()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$activeProduct->id, $closedStoreProduct->id], Product::query()->effectivelyActive($closedStoreProduct->id)->pluck('id')->all());

        // 2-level ProductCategory
        $this->assertEqualsCanonicalizing([$activeCategory->id], ProductCategory::query()->effectivelyActive()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$activeCategory->id, $inactiveCategory->id], ProductCategory::query()->effectivelyActive($inactiveCategory->id)->pluck('id')->all());

        // 2-level ShippingDestination
        $this->assertEqualsCanonicalizing([$activeDest->id], ShippingDestination::query()->effectivelyActive()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$activeDest->id, $closedDest->id], ShippingDestination::query()->effectivelyActive($closedDest->id)->pluck('id')->all());

        // 2-level InvoiceExtraItemPreset
        $this->assertEqualsCanonicalizing([$activePreset->id], InvoiceExtraItemPreset::query()->effectivelyActive()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$activePreset->id, $inactivePreset->id], InvoiceExtraItemPreset::query()->effectivelyActive($inactivePreset->id)->pluck('id')->all());

        // 1/2-level User (includes active company-level admin + active store user, excludes inactive and closed-store users)
        $this->assertEqualsCanonicalizing(
            [$this->companyAdmin->id, $activeStoreUser->id],
            User::query()->effectivelyActive()->pluck('id')->all()
        );
        $this->assertEqualsCanonicalizing(
            [$this->companyAdmin->id, $activeStoreUser->id, $closedStoreUser->id],
            User::query()->effectivelyActive($closedStoreUser->id)->pluck('id')->all()
        );
        $this->assertNotContains($inactiveStoreUser->id, User::query()->effectivelyActive()->pluck('id')->all());
        $this->assertNotContains($inactiveCompanyUser->id, User::query()->effectivelyActive()->pluck('id')->all());

        // 1-level models
        $this->assertEqualsCanonicalizing([$this->activeStore->id], Store::query()->effectivelyActive()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$this->activeStore->id, $this->closedStore->id], Store::query()->effectivelyActive($this->closedStore->id)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$activeBrand->id], Brand::query()->effectivelyActive()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$activeBrand->id, $inactiveBrand->id], Brand::query()->effectivelyActive($inactiveBrand->id)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$activeCustomer->id], Customer::query()->effectivelyActive()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$activeCustomer->id, $inactiveCustomer->id], Customer::query()->effectivelyActive($inactiveCustomer->id)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$activeVendor->id], Vendor::query()->effectivelyActive()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$activeVendor->id, $inactiveVendor->id], Vendor::query()->effectivelyActive($inactiveVendor->id)->pluck('id')->all());

        // Lossless reactivation restores all previously active children automatically
        $this->closedStore->update(['is_active' => true]);
        $this->assertContains($variantClosedStore->id, ProductVariant::query()->effectivelyActive()->pluck('id')->all());
        $this->assertContains($closedStoreProduct->id, Product::query()->effectivelyActive()->pluck('id')->all());
        $this->assertContains($closedStoreUser->id, User::query()->effectivelyActive()->pluck('id')->all());
        // Individually deactivated items stay inactive
        $this->assertNotContains($variantInactiveSelf->id, ProductVariant::query()->effectivelyActive()->pluck('id')->all());
        $this->assertNotContains($variantInactiveParent->id, ProductVariant::query()->effectivelyActive()->pluck('id')->all());
    }

    public function test_barcode_lookup_service_eager_loads_store_and_detects_closed_store_without_n_plus_one(): void
    {
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id]);
        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id, 'is_active' => true]);
        $variant = ProductVariant::factory()->withStock(5)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'is_active' => true,
        ]);
        ProductBarcode::create([
            'company_id' => $this->company->id,
            'store_id' => $this->closedStore->id,
            'product_variant_id' => $variant->id,
            'barcode' => '6220001112223',
        ]);

        $this->closedStore->update(['is_active' => false]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $result = BarcodeLookupService::make()->lookup('6220001112223', $this->closedStore->id);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(BarcodeScanStatus::Inactive, $result->status);
        $this->assertTrue($result->variant->relationLoaded('store'));
        $storeQueries = array_filter($queries, static fn (array $q): bool => str_contains($q['query'], 'from `stores`'));
        $this->assertCount(1, $storeQueries);
    }

    public function test_filament_tables_and_pos_terminal_avoid_n_plus_one_store_queries(): void
    {
        $this->actingAs($this->companyAdmin);

        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id]);
        $category = ProductCategory::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id]);
        $vendor = Vendor::create(['company_id' => $this->company->id, 'name' => 'Perf Vendor', 'is_active' => true]);
        $customer = Customer::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);

        $products = collect();
        for ($i = 1; $i <= 5; $i++) {
            $store = $i % 2 === 0 ? $this->closedStore : $this->activeStore;
            $storeUom = $i % 2 === 0
                ? UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id])
                : $uom;
            $product = Product::factory()->create([
                'company_id' => $this->company->id,
                'store_id' => $store->id,
                'category_id' => $store->id === $this->activeStore->id ? $category->id : null,
                'name_en' => "Perf Product {$i}",
                'name_ar' => "منتج {$i}",
                'is_active' => true,
            ]);
            $products->push($product);

            ProductVariant::factory()->withStock(10)->create([
                'company_id' => $this->company->id,
                'store_id' => $store->id,
                'product_id' => $product->id,
                'uom_id' => $storeUom->id,
                'is_active' => true,
            ]);

            ShippingDestination::factory()->create([
                'company_id' => $this->company->id,
                'store_id' => $store->id,
                'name' => "Zone {$i}",
                'is_active' => true,
            ]);

            InvoiceExtraItemPreset::factory()->create([
                'company_id' => $this->company->id,
                'store_id' => $store->id,
                'name' => "Preset {$i}",
                'is_active' => true,
            ]);

            $manager = User::factory()->create([
                'company_id' => $this->company->id,
                'store_id' => $store->id,
                'is_active' => true,
            ]);
            $manager->assignRole(Roles::STORE_MANAGER->value);

            SaleInvoice::factory()->create([
                'company_id' => $this->company->id,
                'store_id' => $store->id,
                'customer_id' => $customer->id,
                'created_by' => $this->companyAdmin->id,
            ]);

            PurchaseInvoice::create([
                'company_id' => $this->company->id,
                'store_id' => $store->id,
                'vendor_id' => $vendor->id,
                'invoice_number' => "PI-PERF-{$i}",
                'status' => 'draft',
                'received_at' => now(),
                'created_by' => $this->companyAdmin->id,
            ]);
        }

        $this->closedStore->update(['is_active' => false]);

        $pagesToVerify = [
            ListProducts::class => [],
            ListStores::class => [],
            ListSaleInvoices::class => [],
            ListPurchaseInvoices::class => [],
            ManageShippingDestinations::class => [],
            ListInvoiceExtraItemPresets::class => [],
            ListUsers::class => [],
        ];

        foreach ($pagesToVerify as $pageClass => $params) {
            DB::flushQueryLog();
            DB::enableQueryLog();

            Livewire::test($pageClass, $params)->assertSuccessful();

            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            // Detect per-row lazy loading: `where stores.id = ? limit 1` must never fire 5+ times
            $lazyStoreLookups = array_filter(
                $queries,
                static fn (array $q): bool => str_contains($q['query'], 'from `stores`') && str_contains($q['query'], 'limit 1')
            );

            $this->assertLessThanOrEqual(
                1,
                count($lazyStoreLookups),
                "{$pageClass} triggered N+1 lazy store queries: ".count($lazyStoreLookups)
            );
        }

        // VariantsRelationManager
        $productWithMultipleVariants = $products->first();
        for ($v = 1; $v <= 4; $v++) {
            ProductVariant::factory()->withStock(5)->create([
                'company_id' => $this->company->id,
                'store_id' => $this->activeStore->id,
                'product_id' => $productWithMultipleVariants->id,
                'uom_id' => $uom->id,
                'is_active' => true,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(VariantsRelationManager::class, [
            'ownerRecord' => $productWithMultipleVariants->fresh(['store']),
            'pageClass' => EditProduct::class,
        ])->assertSuccessful();
        $variantQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $lazyVariantStoreLookups = array_filter(
            $variantQueries,
            static fn (array $q): bool => str_contains($q['query'], 'from `stores`') && str_contains($q['query'], 'limit 1')
        );
        $this->assertLessThanOrEqual(1, count($lazyVariantStoreLookups), 'VariantsRelationManager triggered N+1 lazy store queries.');

        // PosTerminal renders variants without N+1 store queries
        session()->put($this->companyAdmin->posActiveStoreSessionKey(), $this->activeStore->id);
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(PosTerminal::class)->assertSuccessful();
        $posQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $lazyPosStoreLookups = array_filter(
            $posQueries,
            static fn (array $q): bool => str_contains($q['query'], 'from `stores`') && str_contains($q['query'], 'limit 1')
        );
        $this->assertLessThanOrEqual(2, count($lazyPosStoreLookups), 'PosTerminal triggered N+1 lazy store queries.');
    }

    public function test_inactive_and_active_scopes_filter_own_is_active_column_accurately(): void
    {
        $activeBrand = Brand::create(['company_id' => $this->company->id, 'name_en' => 'Active Brand', 'name_ar' => 'نشط', 'is_active' => true]);
        $inactiveBrand = Brand::create(['company_id' => $this->company->id, 'name_en' => 'Inactive Brand', 'name_ar' => 'غير نشط', 'is_active' => false]);

        $activeProduct = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'is_active' => true]);
        $inactiveProduct = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->activeStore->id, 'is_active' => false]);

        // 1-level Brand
        $this->assertEqualsCanonicalizing([$inactiveBrand->id], Brand::query()->inactive()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$activeBrand->id], Brand::query()->active()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$activeBrand->id, $inactiveBrand->id], Brand::query()->active($inactiveBrand->id)->pluck('id')->all());

        // 2-level Product (own column only, regardless of parent store)
        $closedStoreProduct = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->closedStore->id, 'is_active' => true]);
        $this->closedStore->update(['is_active' => false]);

        $this->assertEqualsCanonicalizing([$inactiveProduct->id], Product::query()->inactive()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$activeProduct->id, $closedStoreProduct->id], Product::query()->active()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$activeProduct->id, $closedStoreProduct->id, $inactiveProduct->id], Product::query()->active($inactiveProduct->id)->pluck('id')->all());
    }
}
