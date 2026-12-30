<?php

namespace Tests\Feature\Localization;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\ExtraItemActionType;
use App\Enums\InvoiceType;
use App\Enums\MovementDirection;
use App\Enums\MovementType;
use App\Enums\Roles;
use App\Filament\Pages\Auth\RegisterCompany;
use App\Filament\Pages\CompanySettingsPage;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\PosTerminal;
use App\Filament\Pages\StoreSettingsPage;
use App\Filament\Resources\Attributes\Pages\ListAttributes;
use App\Filament\Resources\Brands\Pages\ManageBrands;
use App\Filament\Resources\InventoryMovements\Pages\ManageInventoryMovements;
use App\Filament\Resources\InvoiceExtraItemPresets\Pages\ListInvoiceExtraItemPresets;
use App\Filament\Resources\ProductCategories\Pages\CreateProductCategory;
use App\Filament\Resources\ProductCategories\Pages\ListProductCategories;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Filament\Resources\Stores\Pages\CreateStore;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Filament\Resources\Stores\Pages\ListStores;
use App\Filament\Resources\UnitOfMeasures\Pages\CreateUnitOfMeasure;
use App\Filament\Resources\UnitOfMeasures\Pages\ListUnitOfMeasures;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Company;
use App\Models\InventoryMovement;
use App\Models\InvoiceExtraItemPreset;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceItem;
use App\Models\Store;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Notifications\NotifyLowStock;
use App\Services\LocaleService;
use App\Services\OtpService;
use BezhanSalleh\LanguageSwitch\LanguageSwitch;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class V1ArabicOnlyTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $storeA;

    private Store $storeB;

    private User $companyAdmin;

    private User $storeManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create([
            'name_ar' => 'شركة الأسواق المصرية',
            'name_en' => null,
            'phone' => '01012345678',
            'whatsapp_number' => '01012345678',
            'locale' => 'ar',
            'is_active' => true,
        ]);

        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);

        $this->storeA = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_ar' => 'فرع المعادي الرئيسي',
            'name_en' => null,
            'phone' => '01022223333',
            'whatsapp_number' => '01022223333',
            'locale' => 'ar',
            'timezone' => 'Africa/Cairo',
            'is_active' => true,
        ]);

        $this->storeB = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_ar' => 'فرع مدينة نصر',
            'name_en' => null,
            'phone' => '01044445555',
            'whatsapp_number' => '01044445555',
            'locale' => 'ar',
            'timezone' => 'Africa/Cairo',
            'is_active' => true,
        ]);

        setPermissionsTeamId($this->company->id);

        $this->companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->companyAdmin->assignRole(Roles::COMPANY_ADMIN->value);

        $managerRole = Role::firstOrCreate([
            'name' => Roles::STORE_MANAGER->value,
            'company_id' => $this->company->id,
            'guard_name' => 'web',
        ]);
        $managerRole->givePermissionTo(['manage_store_settings', 'access_pos']);

        $this->storeManager = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $this->storeManager->assignRole(Roles::STORE_MANAGER->value);
    }

    public function test_bilingual_flag_defaults_to_false_and_lang_suffix_locks_to_ar(): void
    {
        $this->assertFalse(is_bilingual_enabled());
        $this->assertSame('name_ar', lang_suffix('name'));
        $this->assertSame('store.name_ar', lang_suffix('store.name'));
        $this->assertSame('_ar', lang_suffix());

        // Even if locale is manually switched to English, V1 locks lang_suffix to _ar
        App::setLocale('en');
        $this->assertSame('name_ar', lang_suffix('name'));
        $this->assertSame('store.name_ar', lang_suffix('store.name'));

        // Enabling V2 bilingual mode unlocks dynamic locale resolution
        config()->set('app.bilingual_enabled', true);
        $this->assertTrue(is_bilingual_enabled());
        $this->assertSame('name_en', lang_suffix('name'));

        App::setLocale('ar');
        $this->assertSame('name_ar', lang_suffix('name'));
    }

    public function test_locale_service_locks_to_ar_eg_and_rtl_in_v1_even_under_en_config_or_stale_session(): void
    {
        config()->set('app.bilingual_enabled', false);
        config()->set('app.locale', 'en');
        config()->set('app.full_locale', 'en_US');

        // Seed stale English session values
        Session::put('locale', 'en');
        Session::put('language', 'en');
        Session::put('full_locale', 'en_US');
        Session::put('locale_region', 'US');

        $this->assertSame('ar_EG', LocaleService::getCurrentFullLocale());
        $this->assertSame('rtl', LocaleService::getCurrentLocaleDir());
        $this->assertSame('ar', LocaleService::getCurrentLocaleLangCode());
        $this->assertSame('EG', LocaleService::getCurrentLocaleRegion());

        $service = app(LocaleService::class);
        $service->setCurrentLocale('en_US');

        $this->assertSame('ar', app()->getLocale());
        $this->assertSame('ar', Session::get('locale'));
        $this->assertSame('ar_EG', Session::get('full_locale'));
        $this->assertSame('EG', Session::get('locale_region'));

        $request = Request::create('/app?locale=en', 'GET', cookies: [
            'filament_language_switch_locale' => 'en',
        ]);
        $request->headers->set('Accept-Language', 'en-US,en;q=0.9');
        $request->setLaravelSession(Session::driver());
        Session::put('language', 'en');

        $service->setCurrentLocaleFromRequest($request);

        $this->assertSame('ar', app()->getLocale());
        $this->assertSame('ar_EG', Session::get('full_locale'));

        // Even if App::setLocale('en') is called directly, LocaleService::getCurrentLocale() locks to 'ar'
        App::setLocale('en');
        $this->assertSame('ar', LocaleService::getCurrentLocale());

        // Even if a store has legacy locale = 'en', Store::getResolvedLocale() locks to 'ar' in V1
        $legacyEnglishStore = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_ar' => 'فرع قديم',
            'name_en' => null,
            'locale' => 'en',
        ]);
        $this->assertSame('ar', $legacyEnglishStore->getResolvedLocale());
    }

    public function test_filament_panel_locks_to_arabic_rtl_and_hides_language_switch_in_v1(): void
    {
        $this->actingAs($this->companyAdmin);

        $this->assertFalse(LanguageSwitch::make()->isVisible());
        $this->assertSame(['ar'], LanguageSwitch::make()->getLocales());
        $this->assertSame('ar', LanguageSwitch::make()->getUserPreferredLocale());

        $response = $this->withSession([
            'locale' => 'en',
            'language' => 'en',
            'full_locale' => 'en_US',
        ])
            ->withCookie('filament_language_switch_locale', 'en')
            ->get(Dashboard::getUrl().'?locale=en', [
                'Accept-Language' => 'en-US,en;q=0.9',
            ]);

        $response->assertSuccessful();
        $response->assertSee('dir="rtl"', escape: false);
        $response->assertDontSee('language-switch-component', escape: false);
        $this->assertSame('ar', app()->getLocale());

        // Even when APP_LOCALE=en is misconfigured in .env while APP_BILINGUAL_ENABLED=false,
        // Filament panel routes must still lock to Arabic RTL and never fall back to English.
        config()->set('app.locale', 'en');
        App::setLocale('en');

        $misconfiguredEnvResponse = $this->withSession([
            'locale' => 'en',
            'language' => 'en',
            'full_locale' => 'en_US',
        ])
            ->withCookie('filament_language_switch_locale', 'en')
            ->get(Dashboard::getUrl().'?locale=en', [
                'Accept-Language' => 'en-US,en;q=0.9',
            ]);

        $misconfiguredEnvResponse->assertSuccessful();
        $misconfiguredEnvResponse->assertSee('dir="rtl"', escape: false);
        $this->assertSame('ar', app()->getLocale());

        // Flipping bilingual flag on enables LanguageSwitch dynamically (Octane-safe closure)
        config()->set('app.bilingual_enabled', true);
        $this->assertTrue(LanguageSwitch::make()->isVisible());
        $this->assertSame(['en', 'ar'], LanguageSwitch::make()->getLocales());
    }

    public function test_pos_terminal_hides_language_switcher_and_ignores_switch_locale_in_v1(): void
    {
        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_ar' => 'علبة',
            'name_en' => null,
            'abbreviation_ar' => 'علبة',
            'abbreviation_en' => null,
        ]);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_ar' => 'شاي العروسة',
            'name_en' => null,
            'is_active' => true,
        ]);

        ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'name_ar' => '250 جرام',
            'name_en' => null,
            'is_active' => true,
        ]);

        $this->actingAs($this->storeManager);

        Livewire::test(PosTerminal::class)
            ->assertSuccessful()
            ->assertDontSee('@click="switchPosLanguage(', escape: false)
            ->assertDontSee('ph-globe', escape: false)
            ->assertSee('شاي العروسة')
            ->assertSee('250 جرام')
            ->call('switchLocale', 'en')
            ->assertNoRedirect();

        $this->assertSame('ar', app()->getLocale());
        $this->assertNotSame('en', session('locale'));
    }

    public function test_register_company_hides_english_name_and_generates_safe_slugs_for_arabic_and_symbol_names(): void
    {
        Plan::factory()->create(['slug' => 'trial']);

        $otpMock = Mockery::mock(OtpService::class);
        $otpMock->shouldReceive('verify')
            ->times(3)
            ->andReturnTrue();
        $this->app->instance(OtpService::class, $otpMock);

        // 1. Arabic-only company name
        Livewire::test(RegisterCompany::class)
            ->assertSchemaComponentHidden('company_name_en')
            ->assertSchemaComponentVisible('company_name_ar')
            ->fillForm([
                'company_name_ar' => 'شركة النور للتجارة',
                'company_phone' => '01012345678',
                'name' => 'أحمد محمود',
                'email' => 'arabic-owner@example.com',
                'password' => 'Password123!',
                'passwordConfirmation' => 'Password123!',
                'otp_code' => '123456',
            ])
            ->call('register')
            ->assertHasNoFormErrors();

        $arabicCompany = Company::query()->where('name_ar', 'شركة النور للتجارة')->firstOrFail();
        $this->assertNull($arabicCompany->name_en);
        $this->assertSame('ar', $arabicCompany->locale);
        $this->assertMatchesRegularExpression('/^[a-z0-9]+(?:-[a-z0-9]+)*-\d{5}$/', $arabicCompany->slug);

        // 2. Symbols-only company name falls back to 'company-XXXXX'
        auth()->logout();

        Livewire::test(RegisterCompany::class)
            ->fillForm([
                'company_name_ar' => '*** !!! ###',
                'company_phone' => '01098765432',
                'name' => 'سارة علي',
                'email' => 'symbols-owner@example.com',
                'password' => 'Password123!',
                'passwordConfirmation' => 'Password123!',
                'otp_code' => '654321',
            ])
            ->call('register')
            ->assertHasNoFormErrors();

        $symbolCompany = Company::query()->where('name_ar', '*** !!! ###')->firstOrFail();
        $this->assertNull($symbolCompany->name_en);
        $this->assertSame('ar', $symbolCompany->locale);
        $this->assertMatchesRegularExpression('/^company-\d{5}$/', $symbolCompany->slug);

        // 3. Long 150-char Arabic name (well under maxLength:255) whose ASCII transliteration exceeds 255 chars (300 chars)
        auth()->logout();
        $longArabicName = str_repeat('ش', 150);

        Livewire::test(RegisterCompany::class)
            ->fillForm([
                'company_name_ar' => $longArabicName,
                'company_phone' => '01055554444',
                'name' => 'كريم حسن',
                'email' => 'long-arabic-owner@example.com',
                'password' => 'Password123!',
                'passwordConfirmation' => 'Password123!',
                'otp_code' => '789012',
            ])
            ->call('register')
            ->assertHasNoFormErrors();

        $longCompany = Company::query()->where('name_ar', $longArabicName)->firstOrFail();
        $this->assertNull($longCompany->name_en);
        $this->assertLessThanOrEqual(255, strlen($longCompany->slug));
        $this->assertMatchesRegularExpression('/^[a-z0-9]+(?:-[a-z0-9]+)*-\d{5}$/', $longCompany->slug);
    }

    public function test_company_settings_and_store_forms_hide_english_and_localization_tab_in_v1(): void
    {
        $this->actingAs($this->companyAdmin);

        // CompanySettingsPage
        Livewire::test(CompanySettingsPage::class)
            ->assertSchemaComponentHidden('name_en')
            ->assertSchemaComponentHidden('locale')
            ->assertSchemaComponentVisible('name_ar')
            ->fillForm([
                'name_ar' => 'شركة الأسواق المصرية المحدثة',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->company->refresh();
        $this->assertSame('شركة الأسواق المصرية المحدثة', $this->company->name_ar);
        $this->assertNull($this->company->name_en);

        // CreateStore (Choice A: Localization tab hidden; timezone/locale default in DB)
        Livewire::test(CreateStore::class)
            ->assertSchemaComponentHidden('name_en')
            ->assertSchemaComponentHidden('locale')
            ->assertSchemaComponentHidden('timezone')
            ->assertSchemaComponentVisible('name_ar')
            ->fillForm([
                'name_ar' => 'فرع الزمالك الجديد',
                'is_active' => true,
                'receipt_show_logo' => '1',
                'receipt_show_address' => '1',
                'working_hours' => [],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $newStore = Store::query()->where('name_ar', 'فرع الزمالك الجديد')->firstOrFail();
        $this->assertNull($newStore->name_en);
        $this->assertSame('ar', $newStore->locale);
        $this->assertSame('Africa/Cairo', $newStore->timezone);

        // EditStore
        Livewire::test(EditStore::class, ['record' => $newStore->getRouteKey()])
            ->assertSchemaComponentHidden('name_en')
            ->assertSchemaComponentHidden('locale')
            ->assertSchemaComponentHidden('timezone')
            ->fillForm([
                'name_ar' => 'فرع الزمالك المعدل',
                'images' => [],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('فرع الزمالك المعدل', $newStore->fresh()->name_ar);
        $this->assertNull($newStore->fresh()->name_en);

        // StoreSettingsPage (Store-level user)
        $this->actingAs($this->storeManager);

        Livewire::test(StoreSettingsPage::class)
            ->assertSchemaComponentHidden('name_en')
            ->assertSchemaComponentHidden('locale')
            ->assertSchemaComponentHidden('timezone')
            ->fillForm([
                'name_ar' => 'فرع المعادي المحدث',
                'receipt_show_logo' => '1',
                'receipt_show_address' => '1',
                'working_hours' => [],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->storeA->refresh();
        $this->assertSame('فرع المعادي المحدث', $this->storeA->name_ar);
        $this->assertNull($this->storeA->name_en);
        $this->assertSame('ar', $this->storeA->locale);
    }

    public function test_catalog_forms_hide_english_fields_and_save_arabic_only_records_with_null_en(): void
    {
        $this->actingAs($this->companyAdmin);

        // 1. UnitOfMeasureForm
        Livewire::test(CreateUnitOfMeasure::class)
            ->assertSchemaComponentHidden('name_en')
            ->assertSchemaComponentHidden('abbreviation_en')
            ->assertSchemaComponentVisible('name_ar')
            ->assertSchemaComponentVisible('abbreviation_ar')
            ->fillForm([
                'store_id' => $this->storeA->id,
                'name_ar' => 'شوال كبير',
                'abbreviation_ar' => 'شوال',
                'allow_decimals' => false,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $uom = UnitOfMeasure::query()->where('name_ar', 'شوال كبير')->firstOrFail();
        $this->assertNull($uom->name_en);
        $this->assertNull($uom->abbreviation_en);

        // 2. ProductCategoryForm
        Livewire::test(CreateProductCategory::class)
            ->assertSchemaComponentHidden('name_en')
            ->assertSchemaComponentHidden('description_en')
            ->assertSchemaComponentVisible('name_ar')
            ->assertSchemaComponentVisible('description_ar')
            ->fillForm([
                'store_id' => $this->storeA->id,
                'name_ar' => 'مشروبات ساخنة',
                'description_ar' => 'قسم الشاي والقهوة',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $category = ProductCategory::query()->where('name_ar', 'مشروبات ساخنة')->firstOrFail();
        $this->assertNull($category->name_en);
        $this->assertNull($category->description_en);

        // 3. BrandResource
        Livewire::test(ManageBrands::class)
            ->mountAction('create')
            ->assertSchemaComponentHidden('name_en')
            ->assertSchemaComponentVisible('name_ar')
            ->fillForm([
                'name_ar' => 'جهينة',
                'is_active' => true,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $brand = Brand::query()->where('name_ar', 'جهينة')->firstOrFail();
        $this->assertNull($brand->name_en);

        // 4. AttributeResource
        Livewire::test(ListAttributes::class)
            ->mountAction('create')
            ->assertSchemaComponentHidden('name_en')
            ->assertSchemaComponentVisible('name_ar')
            ->fillForm([
                'store_id' => $this->storeA->id,
                'name_ar' => 'الحجم',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $attribute = Attribute::query()->where('name_ar', 'الحجم')->firstOrFail();
        $this->assertNull($attribute->name_en);

        // 5. ProductForm (Create modal on ListProducts + EditProduct)
        Livewire::test(ListProducts::class)
            ->mountAction('create')
            ->assertSchemaComponentHidden('name_en')
            ->assertSchemaComponentHidden('description_en')
            ->assertSchemaComponentVisible('name_ar')
            ->assertSchemaComponentVisible('description_ar')
            ->fillForm([
                'store_id' => $this->storeA->id,
                'category_id' => $category->id,
                'brand_id' => $brand->id,
                'name_ar' => 'عصير برتقال طبيعي',
                'description_ar' => 'عصير طازج بدون سكر مضاف',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $product = Product::query()->where('name_ar', 'عصير برتقال طبيعي')->firstOrFail();
        $this->assertNull($product->name_en);
        $this->assertNull($product->description_en);

        // 6. VariantsRelationManager (create variant with name_en = null + inline Attribute & AttributeValue creation as company-level admin)
        $relationTest = Livewire::test(VariantsRelationManager::class, [
            'ownerRecord' => $product,
            'pageClass' => EditProduct::class,
        ])
            ->mountAction(TestAction::make('create')->table())
            ->assertSchemaComponentHidden('name_en')
            ->assertSchemaComponentVisible('name_ar')
            ->set('mountedActions.0.data.variant_attributes', [
                'attr-row-1' => [
                    'attribute_id' => null,
                    'attribute_value_id' => null,
                ],
            ])
            ->fillForm([
                'name_ar' => 'عبوة 1 لتر',
                'uom_id' => $uom->id,
                'quantity' => 5,
                'purchase_price' => 20,
                'retail_price' => 30,
                'barcodes' => [],
            ]);

        // Inline create Attribute via Select createOptionAction as company-level admin (verifies store_id fix!)
        $relationTest
            ->callAction(
                TestAction::make('createOption')->schemaComponent('variant_attributes.attr-row-1.attribute_id'),
                ['name_ar' => 'النكهة'],
            )
            ->assertHasNoActionErrors();

        $inlineAttribute = Attribute::query()->where('name_ar', 'النكهة')->firstOrFail();
        $this->assertSame($this->storeA->id, $inlineAttribute->store_id);
        $this->assertNull($inlineAttribute->name_en);

        // Inline create AttributeValue via Select createOptionAction
        $relationTest
            ->callAction(
                TestAction::make('createOption')->schemaComponent('variant_attributes.attr-row-1.attribute_value_id'),
                ['value_ar' => 'برتقال وجزر'],
            )
            ->assertHasNoActionErrors();

        $inlineValue = AttributeValue::query()->where('value_ar', 'برتقال وجزر')->firstOrFail();
        $this->assertSame($inlineAttribute->id, $inlineValue->attribute_id);
        $this->assertNull($inlineValue->value_en);

        // Finish creating the variant and verify table renders name_en = null without TypeError
        $relationTest
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $variant = ProductVariant::query()->where('name_ar', 'عبوة 1 لتر')->firstOrFail();
        $this->assertNull($variant->name_en);

        Livewire::test(VariantsRelationManager::class, [
            'ownerRecord' => $product,
            'pageClass' => EditProduct::class,
        ])
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$variant])
            ->assertSee('عبوة 1 لتر')
            ->callTableAction('edit', $variant, [
                'name_ar' => 'عبوة 1 لتر مطورة',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame('عبوة 1 لتر مطورة', $variant->fresh()->name_ar);
        $this->assertNull($variant->fresh()->name_en);
    }

    public function test_affected_tables_hide_english_columns_and_render_search_sort_arabic_only_rows(): void
    {
        $this->actingAs($this->companyAdmin);

        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_ar' => 'كيلوجرام',
            'name_en' => null,
            'abbreviation_ar' => 'كجم',
            'abbreviation_en' => null,
        ]);

        $category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_ar' => 'مخبوزات طازجة',
            'name_en' => null,
        ]);

        $brand = Brand::create([
            'company_id' => $this->company->id,
            'name_ar' => 'المراعي',
            'name_en' => null,
            'is_active' => true,
        ]);

        $attribute = Attribute::create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_ar' => 'اللون',
            'name_en' => null,
        ]);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name_ar' => 'خبز بلدي',
            'name_en' => null,
        ]);

        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'name_ar' => 'رغيف كبير',
            'name_en' => null,
        ]);

        $movement = InventoryMovement::create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'variant_id' => $variant->id,
            'user_id' => $this->companyAdmin->id,
            'type' => MovementType::OpeningStock,
            'direction' => MovementDirection::In,
            'quantity' => 10,
        ]);

        $presetA = InvoiceExtraItemPreset::create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name' => 'خدمة توصيل سريع',
            'action_type' => ExtraItemActionType::Addition,
            'amount' => 25,
            'invoice_type' => InvoiceType::SaleInvoice,
            'is_active' => true,
        ]);

        $presetB = InvoiceExtraItemPreset::create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'name' => 'تغليف هدايا',
            'action_type' => ExtraItemActionType::Addition,
            'amount' => 15,
            'invoice_type' => InvoiceType::SaleInvoice,
            'is_active' => true,
        ]);

        // 1. StoresTable: hides name_en, sorts & searches name_ar
        Livewire::test(ListStores::class)
            ->assertTableColumnHidden('name_en')
            ->assertTableColumnVisible('name_ar')
            ->assertCanSeeTableRecords([$this->storeA, $this->storeB])
            ->sortTable('name_ar', 'asc')
            ->assertCanSeeTableRecords([$this->storeA, $this->storeB])
            ->searchTable('المعادي')
            ->assertCanSeeTableRecords([$this->storeA])
            ->assertCanNotSeeTableRecords([$this->storeB]);

        // 2. ProductCategoriesTable
        Livewire::test(ListProductCategories::class)
            ->assertTableColumnHidden('name_en')
            ->assertTableColumnVisible('name_ar')
            ->assertCanSeeTableRecords([$category]);

        // 3. BrandResource table
        Livewire::test(ManageBrands::class)
            ->assertTableColumnHidden('name_en')
            ->assertTableColumnVisible('name_ar')
            ->assertCanSeeTableRecords([$brand]);

        // 4. AttributeResource table
        Livewire::test(ListAttributes::class)
            ->assertTableColumnHidden('name_en')
            ->assertTableColumnVisible('name_ar')
            ->searchTable('اللون')
            ->assertCanSeeTableRecords([$attribute]);

        // 5. UnitOfMeasuresTable
        Livewire::test(ListUnitOfMeasures::class)
            ->assertTableColumnHidden('name_en')
            ->assertTableColumnHidden('abbreviation_en')
            ->assertTableColumnVisible('name_ar')
            ->assertTableColumnVisible('abbreviation_ar')
            ->searchTable('كيلوجرام')
            ->assertCanSeeTableRecords([$uom]);

        // 6. UsersTable + UserForm (store relationship uses lang_suffix('name'))
        Livewire::test(ListUsers::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$this->companyAdmin, $this->storeManager])
            ->assertSee('فرع المعادي الرئيسي')
            ->filterTable('store_id', $this->storeA->id)
            ->assertCanSeeTableRecords([$this->storeManager])
            ->assertCanNotSeeTableRecords([$this->companyAdmin]);

        Livewire::test(CreateUser::class)
            ->assertSuccessful();

        // 7. InventoryMovementResource (store.name_ar search/sort + variant search + null variant.name_en)
        Livewire::test(ManageInventoryMovements::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$movement])
            ->assertSee('فرع المعادي الرئيسي')
            ->assertSee('رغيف كبير')
            ->sortTable('store.name_ar', 'asc')
            ->assertCanSeeTableRecords([$movement])
            ->searchTable('المعادي')
            ->assertCanSeeTableRecords([$movement])
            ->searchTable('رغيف كبير')
            ->assertCanSeeTableRecords([$movement])
            ->filterTable('store_id', $this->storeA->id)
            ->assertCanSeeTableRecords([$movement]);

        // 8. InvoiceExtraItemPresetsTable (fixes store.name SQL crash; searches & sorts store.name_ar)
        Livewire::test(ListInvoiceExtraItemPresets::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$presetA, $presetB])
            ->sortTable('store.name_ar', 'asc')
            ->assertCanSeeTableRecords([$presetA, $presetB])
            ->searchTable('المعادي')
            ->assertCanSeeTableRecords([$presetA])
            ->assertCanNotSeeTableRecords([$presetB]);
    }

    public function test_notify_low_stock_formats_pure_arabic_in_v1_and_bilingual_in_v2(): void
    {
        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
        ]);
        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_ar' => 'لبن طازج',
            'name_en' => 'Fresh Milk',
        ]);

        $arabicOnlyVariant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'name_ar' => 'عبوة 1 لتر',
            'name_en' => null,
            'quantity' => 2,
            'low_stock_threshold' => 5,
        ]);

        $bilingualVariant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'name_ar' => 'عبوة 2 لتر',
            'name_en' => '2 Liter Pack',
            'quantity' => 1,
            'low_stock_threshold' => 5,
        ]);

        // V1 with name_en = null -> pure Arabic, no slash
        config()->set('app.bilingual_enabled', false);
        $v1NullBody = (new NotifyLowStock($arabicOnlyVariant))->toDatabase($this->companyAdmin)['body'];
        $this->assertStringContainsString('عبوة 1 لتر', $v1NullBody);
        $this->assertStringNotContainsString(' / ', $v1NullBody);

        // V1 with name_en populated -> still pure Arabic only
        $v1BothBody = (new NotifyLowStock($bilingualVariant))->toDatabase($this->companyAdmin)['body'];
        $this->assertStringContainsString('عبوة 2 لتر', $v1BothBody);
        $this->assertStringNotContainsString('2 Liter Pack', $v1BothBody);
        $this->assertStringNotContainsString(' / ', $v1BothBody);

        // V2 with both populated -> bilingual with ' / '
        config()->set('app.bilingual_enabled', true);
        $v2BothBody = (new NotifyLowStock($bilingualVariant))->toDatabase($this->companyAdmin)['body'];
        $this->assertStringContainsString('عبوة 2 لتر / 2 Liter Pack', $v2BothBody);

        // V2 with name_en = null -> Arabic only, no dangling ' / '
        $v2NullBody = (new NotifyLowStock($arabicOnlyVariant))->toDatabase($this->companyAdmin)['body'];
        $this->assertStringContainsString('عبوة 1 لتر', $v2NullBody);
        $this->assertStringNotContainsString(' / ', $v2NullBody);
    }

    public function test_product_and_variant_where_name_like_does_not_leak_cross_tenant_records_and_model_fallbacks(): void
    {
        $otherCompany = Company::factory()->create(['is_active' => true]);
        $otherStore = Store::factory()->create(['company_id' => $otherCompany->id]);

        $uomA = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_ar' => 'قطعة',
            'name_en' => null,
        ]);
        $uomB = UnitOfMeasure::factory()->create([
            'company_id' => $otherCompany->id,
            'store_id' => $otherStore->id,
            'name_ar' => 'قطعة',
            'name_en' => null,
        ]);

        $categoryA = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_ar' => 'ألبان',
            'name_en' => null,
        ]);

        $productA = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'category_id' => $categoryA->id,
            'name_ar' => 'جبنة بيضاء',
            'name_en' => null,
        ]);

        $variantA = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $productA->id,
            'uom_id' => $uomA->id,
            'name_ar' => 'نصف كيلو',
            'name_en' => null,
        ]);

        $productB = Product::factory()->create([
            'company_id' => $otherCompany->id,
            'store_id' => $otherStore->id,
            'name_ar' => 'جبنة بيضاء منافس',
            'name_en' => 'Competitor Cheese',
        ]);

        ProductVariant::factory()->create([
            'company_id' => $otherCompany->id,
            'store_id' => $otherStore->id,
            'product_id' => $productB->id,
            'uom_id' => $uomB->id,
            'name_ar' => 'نصف كيلو منافس',
            'name_en' => 'Competitor Half Kilo',
        ]);

        $this->actingAs($this->companyAdmin);

        $foundProducts = Product::query()->whereNameLike('جبنة بيضاء')->pluck('id')->all();
        $this->assertSame([$productA->id], $foundProducts);

        $foundVariants = ProductVariant::query()->whereNameLike('نصف كيلو')->pluck('id')->all();
        $this->assertSame([$variantA->id], $foundVariants);

        // V2 null-fallback check: switching to bilingual EN with name_en = null falls back to name_ar cleanly
        config()->set('app.bilingual_enabled', true);
        App::setLocale('en');

        $this->assertSame('فرع المعادي الرئيسي', $this->storeA->name);
        $this->assertSame('ألبان', $categoryA->name);
        $this->assertSame('قطعة', $uomA->name);
        $this->assertSame('جبنة بيضاء', $productA->name);
        $this->assertSame('نصف كيلو', $variantA->name);
    }

    public function test_new_v1_translation_keys_resolve_in_arabic_and_english(): void
    {
        $keys = [
            'app.description',
            'app.company_name',
            'unit_of_measure.abbreviation',
            'unit_of_measure.abbreviation_helper',
        ];

        foreach (['ar', 'en'] as $locale) {
            foreach ($keys as $key) {
                $translated = __($key, [], $locale);
                $this->assertNotSame($key, $translated, "Missing translation key [{$key}] for locale [{$locale}]");
                $this->assertNotEmpty($translated, "Empty translation key [{$key}] for locale [{$locale}]");
            }
        }
    }

    public function test_thermal_invoice_receipt_renders_rtl_arabic_with_null_english_columns_and_stale_en_session(): void
    {
        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_ar' => 'علبة',
            'name_en' => null,
            'abbreviation_ar' => 'علبة',
            'abbreviation_en' => null,
        ]);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_ar' => 'قهوة تركي',
            'name_en' => null,
        ]);

        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'name_ar' => 'محوج وسط',
            'name_en' => null,
        ]);

        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'created_by' => $this->storeManager->id,
        ]);

        SaleInvoiceItem::create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $variant->id,
            'quantity' => 2,
            'unit_price' => 50,
            'purchase_price' => 30,
            'discount_amount' => 0,
            'line_total_discount' => 0,
            'line_total' => 100,
        ]);

        $invoice->load(['items.variant.product', 'store', 'customer', 'extraItems', 'createdBy']);

        // Simulate stale English session while V1 Arabic-only is active
        Session::put('locale', 'en');
        Session::put('full_locale', 'en_US');

        $html = view('print.thermal.invoice', [
            'invoice' => $invoice,
            'store' => $this->storeA,
            'type' => InvoiceType::SaleInvoice->value,
            'logoUrl' => null,
            'receiptAddress' => null,
        ])->render();

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('فرع المعادي الرئيسي', $html);
        $this->assertStringContainsString('قهوة تركي - محوج وسط', $html);
    }
}
