<?php

namespace Tests\Feature;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\Roles;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\PosTerminal;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Services\LocaleService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Livewire\Livewire;
use Tests\TestCase;

class PosTerminalLocaleTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Store $storeA;

    protected Store $storeB;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.bilingual_enabled', true);
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);

        $this->storeA = Store::factory()->create(['company_id' => $this->company->id]);
        $this->storeB = Store::factory()->create(['company_id' => $this->company->id]);
    }

    private function createUserWithRole(Roles $role, ?int $storeId = null, ?Company $company = null): User
    {
        auth()->logout();

        $targetCompany = $company ?? $this->company;

        /** @var User $user */
        $user = User::factory()->create([
            'company_id' => $targetCompany->id,
            'store_id' => $storeId,
            'is_active' => true,
        ]);

        setPermissionsTeamId($targetCompany->id);
        $user->assignRole($role->value);

        return $user;
    }

    public function test_cashier_can_switch_pos_language_between_arabic_and_english(): void
    {
        $cashier = $this->createUserWithRole(Roles::CASHIER, $this->storeA->id);
        $this->actingAs($cashier);
        setPermissionsTeamId($this->company->id);

        // Switch from default Arabic to English
        Livewire::test(PosTerminal::class)
            ->call('switchLocale', 'en')
            ->assertHasNoErrors()
            ->assertRedirect(PosTerminal::getUrl());

        $this->assertSame('en', session('locale'));
        $this->assertSame('en_US', session('full_locale'));
        $this->assertSame('en', App::getLocale());

        // Simulate a subsequent Livewire persistent-middleware call (AppLocale) before reload
        $request = Request::create(PosTerminal::getUrl(), 'POST');
        $request->setLaravelSession(session()->driver());
        app(LocaleService::class)->setCurrentLocaleFromRequest($request);
        $this->assertSame('en', session('locale'));

        // Reset in-memory locale to default 'ar' so GET truly tests SwitchLanguageLocale middleware
        App::setLocale('ar');

        $enResponse = $this->withSession(['locale' => 'en', 'full_locale' => 'en_US'])->get(PosTerminal::getUrl());
        $enResponse->assertOk();
        $enResponse->assertSee('dir="ltr"', false);
        $enResponse->assertSee("switchPosLanguage('ar')", false);
        $enResponse->assertSee('<span>ع</span>', false);
        $enResponse->assertDontSee('<span>AR</span>', false);
        $enResponse->assertDontSee('top-full mt-2 left-0', false);

        // Normal Filament panel page also respects English after AppLocale runs
        App::setLocale('ar');
        $this->withSession(['locale' => 'en', 'full_locale' => 'en_US'])
            ->get(Dashboard::getUrl())
            ->assertOk()
            ->assertSee('dir="ltr"', false);

        // Switch back from English to Arabic
        Livewire::test(PosTerminal::class)
            ->call('switchLocale', 'ar')
            ->assertHasNoErrors()
            ->assertRedirect(PosTerminal::getUrl());

        $this->assertSame('ar', session('locale'));
        $this->assertSame('ar_EG', session('full_locale'));
        $this->assertSame('ar', App::getLocale());

        App::setLocale('en');

        $arResponse = $this->withSession(['locale' => 'ar', 'full_locale' => 'ar_EG'])->get(PosTerminal::getUrl());
        $arResponse->assertOk();
        $arResponse->assertSee('dir="rtl"', false);
        $arResponse->assertSee("switchPosLanguage('en')", false);
        $arResponse->assertSee('<span>EN</span>', false);
    }

    public function test_switch_locale_falls_back_to_default_for_unsupported_locales(): void
    {
        $cashier = $this->createUserWithRole(Roles::CASHIER, $this->storeA->id);
        $this->actingAs($cashier);
        setPermissionsTeamId($this->company->id);

        session()->put('locale', 'en');
        session()->put('full_locale', 'en_US');

        Livewire::test(PosTerminal::class)
            ->call('switchLocale', 'fr')
            ->assertHasNoErrors()
            ->assertRedirect(PosTerminal::getUrl());

        $queuedCookie = collect(cookie()->getQueuedCookies())
            ->first(fn ($cookie) => $cookie->getName() === 'filament_language_switch_locale');

        $this->assertNotNull($queuedCookie);
        $this->assertSame('ar', $queuedCookie->getValue());
        $this->assertSame('ar', session('locale'));
        $this->assertSame('ar_EG', session('full_locale'));
        $this->assertSame('ar', App::getLocale());
    }

    public function test_company_admin_preserves_selected_store_across_manual_refreshes_and_language_switch(): void
    {
        $admin = $this->createUserWithRole(Roles::COMPANY_ADMIN, null);
        $this->actingAs($admin);
        setPermissionsTeamId($this->company->id);

        $sessionKey = 'pos_active_store_id_'.$this->company->id.'_'.$admin->id;

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', null)
            ->call('changeStore', $this->storeB->id)
            ->assertRedirect(PosTerminal::getUrl());

        $this->assertSame($this->storeB->id, session($sessionKey));

        // Simulate manual F5 page refresh / following redirect (fresh mount without calling changeStore)
        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->storeB->id)
            // Switching to Store A updates the persisted selection across subsequent refreshes
            ->call('changeStore', $this->storeA->id)
            ->assertRedirect(PosTerminal::getUrl());

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->storeA->id)
            ->call('switchLocale', 'en')
            ->assertRedirect(PosTerminal::getUrl());

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->storeA->id);

        // If the persisted store is deleted and only one active store remains, mount auto-selects it and updates the session key
        $this->storeA->delete();

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->storeB->id);

        $this->assertSame($this->storeB->id, session($sessionKey));
    }

    public function test_store_level_user_and_cross_company_admin_cannot_forge_persisted_store_id(): void
    {
        $otherCompany = Company::factory()->create(['is_active' => true]);
        app(CreateDefaultCompanyRolesAction::class)->execute($otherCompany);
        $otherStore = Store::factory()->create(['company_id' => $otherCompany->id]);

        // Store-level cashier in Store A stays pinned to Store A even if session has Store B
        $cashier = $this->createUserWithRole(Roles::CASHIER, $this->storeA->id);
        $this->actingAs($cashier);
        setPermissionsTeamId($this->company->id);
        session()->put('pos_active_store_id_'.$this->company->id.'_'.$cashier->id, $this->storeB->id);

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->storeA->id);

        // Company Admin in Company A ignores and clears a forged store ID from Company B
        $admin = $this->createUserWithRole(Roles::COMPANY_ADMIN, null);
        $this->actingAs($admin);
        setPermissionsTeamId($this->company->id);
        $adminKey = 'pos_active_store_id_'.$this->company->id.'_'.$admin->id;
        session()->put($adminKey, $otherStore->id);

        Livewire::test(PosTerminal::class)
            ->assertSet('storeId', null);

        $this->assertFalse(session()->has($adminKey));
    }

    public function test_get_localized_cart_labels_returns_store_scoped_bilingual_names(): void
    {
        $taxClass = TaxClass::factory()->create(['company_id' => $this->company->id]);

        $categoryA = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
        ]);
        $productA = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'category_id' => $categoryA->id,
            'tax_class_id' => $taxClass->id,
            'name_en' => 'Espresso Roast',
            'name_ar' => 'قهوة إسبريسو',
        ]);
        $uomA = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_en' => 'Bag',
            'name_ar' => 'كيس',
        ]);
        $variantA = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $productA->id,
            'uom_id' => $uomA->id,
            'name_en' => '500g',
            'name_ar' => '500 جم',
        ]);

        // Another store's variant must not leak into Store A's lookup
        $categoryB = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
        ]);
        $productB = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'category_id' => $categoryB->id,
            'tax_class_id' => $taxClass->id,
            'name_en' => 'Store B Tea',
            'name_ar' => 'شاي فرع ب',
        ]);
        $variantB = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'product_id' => $productB->id,
            'uom_id' => $uomA->id,
        ]);

        $admin = $this->createUserWithRole(Roles::COMPANY_ADMIN, null);
        $this->actingAs($admin);
        setPermissionsTeamId($this->company->id);

        // Without selecting a store, RPC returns store-selection error cleanly
        $noStoreComponent = Livewire::test(PosTerminal::class);
        $noStoreRes = $noStoreComponent->instance()->getLocalizedCartLabels([$variantA->id]);
        $this->assertFalse($noStoreRes['success']);
        $this->assertSame(__('pos.select_store_first'), $noStoreRes['message']);

        // With Store A selected in English
        app(LocaleService::class)->setCurrentLocale('en');
        Livewire::test(PosTerminal::class)
            ->call('changeStore', $this->storeA->id)
            ->assertRedirect(PosTerminal::getUrl());

        $component = Livewire::test(PosTerminal::class)
            ->assertSet('storeId', $this->storeA->id);

        $enRes = $component->instance()->getLocalizedCartLabels([$variantA->id, $variantB->id, 0, -1]);
        $this->assertTrue($enRes['success']);
        $this->assertArrayHasKey($variantA->id, $enRes['data']['variants']);
        $this->assertArrayNotHasKey($variantB->id, $enRes['data']['variants']);
        $this->assertSame('Espresso Roast - 500g', $enRes['data']['variants'][$variantA->id]['name']);
        $this->assertSame('Bag', $enRes['data']['variants'][$variantA->id]['uom_name']);

        // Empty/invalid-only IDs return an empty map cleanly
        $emptyRes = $component->instance()->getLocalizedCartLabels(['invalid', 0]);
        $this->assertTrue($emptyRes['success']);
        $this->assertSame([], $emptyRes['data']['variants']);

        // Switch locale to Arabic and re-fetch
        app(LocaleService::class)->setCurrentLocale('ar');
        $arRes = $component->instance()->getLocalizedCartLabels([$variantA->id]);
        $this->assertTrue($arRes['success']);
        $this->assertSame('قهوة إسبريسو - 500 جم', $arRes['data']['variants'][$variantA->id]['name']);
        $this->assertSame('كيس', $arRes['data']['variants'][$variantA->id]['uom_name']);
    }
}
