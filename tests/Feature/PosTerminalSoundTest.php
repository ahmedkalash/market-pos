<?php

namespace Tests\Feature;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\Roles;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SoundType;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\PosTerminal;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Js;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PosTerminalSoundTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Store $store;

    protected User $companyAdmin;

    protected User $cashier;

    protected ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);

        $this->store = Store::factory()->create(['company_id' => $this->company->id]);

        $this->companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        setPermissionsTeamId($this->company->id);
        $this->companyAdmin->assignRole(Roles::COMPANY_ADMIN->value);

        $this->cashier = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->cashier->assignRole(Roles::CASHIER->value);

        $category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $taxClass = TaxClass::factory()->create([
            'company_id' => $this->company->id,
        ]);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'category_id' => $category->id,
            'tax_class_id' => $taxClass->id,
        ]);

        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $this->variant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 25.00,
        ]);
    }

    public function test_pos_terminal_renders_unified_sound_engine_and_mute_button_in_english_and_arabic(): void
    {
        config()->set('app.bilingual_enabled', true);
        $this->actingAs($this->cashier);
        setPermissionsTeamId($this->company->id);

        App::setLocale('en');
        $enResponse = $this->withSession(['locale' => 'en', 'full_locale' => 'en_US'])
            ->get(PosTerminal::getUrl());

        $enResponse->assertOk();
        $enResponse->assertSee('window.PosSoundEngine = engine;', false);
        $enResponse->assertSee("window.addEventListener('play-sound'", false);
        $enResponse->assertDontSee('legacy_event_map', false);
        $enResponse->assertSee('toggleSoundMute()', false);
        $enResponse->assertSee(__('pos.sound_on', [], 'en'), false);
        $enResponse->assertSee(__('pos.sound_off', [], 'en'), false);

        App::setLocale('ar');
        $arResponse = $this->withSession(['locale' => 'ar', 'full_locale' => 'ar_EG'])
            ->get(PosTerminal::getUrl());

        $arResponse->assertOk();
        $arResponse->assertSee('window.PosSoundEngine = engine;', false);
        $arResponse->assertSee("window.addEventListener('play-sound'", false);
        $arResponse->assertSee('toggleSoundMute()', false);
        $arResponse->assertSee(Js::from(__('pos.sound_on', [], 'ar'))->toHtml(), false);
        $arResponse->assertSee(Js::from(__('pos.sound_off', [], 'ar'))->toHtml(), false);
    }

    public function test_filament_dashboard_renders_unified_sound_engine(): void
    {
        $this->actingAs($this->companyAdmin);
        setPermissionsTeamId($this->company->id);

        $response = $this->get(Dashboard::getUrl());

        $response->assertOk();
        $response->assertSee('window.PosSoundEngine = engine;', false);
        $response->assertSee("window.addEventListener('play-sound'", false);
        $response->assertDontSee('legacy_event_map', false);
        $response->assertSee('window.__posFormEnterBound', false);
    }

    public function test_process_checkout_dispatches_error_sound_on_validation_business_missing_store_and_authorization_failures(): void
    {
        $this->actingAs($this->cashier);
        setPermissionsTeamId($this->company->id);

        // 1. Validation failure (empty cart)
        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [], [
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertDispatched('play-sound', type: SoundType::Error->value);

        // 2. Business logic failure (insufficient stock)
        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [[
                'variant_id' => $this->variant->id,
                'qty' => 999,
                'price_type' => PriceType::Retail->value,
            ]], [
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertDispatched('play-sound', type: SoundType::Error->value);

        // 3. Missing store failure (company admin without selected store across multiple active stores)
        Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);
        $this->actingAs($this->companyAdmin);
        setPermissionsTeamId($this->company->id);

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [[
                'variant_id' => $this->variant->id,
                'qty' => 1,
                'price_type' => PriceType::Retail->value,
            ]], [
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertDispatched('play-sound', type: SoundType::Error->value);

        // 4. Unauthorized failure (cashier missing finalize_sale_invoice)
        $limitedUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        setPermissionsTeamId($this->company->id);
        $limitedUser->givePermissionTo([
            Permission::findByName('access_pos', 'web'),
            Permission::findByName('create_sale_invoice', 'web'),
        ]);
        $this->actingAs($limitedUser);

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [[
                'variant_id' => $this->variant->id,
                'qty' => 1,
                'price_type' => PriceType::Retail->value,
            ]], [
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertDispatched('play-sound', type: SoundType::Error->value);
    }

    public function test_successful_checkout_does_not_dispatch_server_play_sound_event(): void
    {
        $this->actingAs($this->cashier);
        setPermissionsTeamId($this->company->id);

        Livewire::test(PosTerminal::class)
            ->call('processCheckout', [[
                'variant_id' => $this->variant->id,
                'qty' => 2,
                'price_type' => PriceType::Retail->value,
            ]], [
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertDispatched('checkout-successful')
            ->assertNotDispatched('play-sound');
    }

    public function test_hold_cart_dispatches_error_sound_on_failure_and_stays_silent_on_success(): void
    {
        // 1. Validation failure (empty cart)
        $this->actingAs($this->cashier);
        setPermissionsTeamId($this->company->id);

        Livewire::test(PosTerminal::class)
            ->call('holdCart', [], [
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertDispatched('play-sound', type: SoundType::Error->value);

        // 2. Unauthorized failure (missing create_sale_invoice)
        $unauthorizedUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        setPermissionsTeamId($this->company->id);
        $unauthorizedUser->givePermissionTo([
            Permission::findByName('access_pos', 'web'),
        ]);
        $this->actingAs($unauthorizedUser);

        Livewire::test(PosTerminal::class)
            ->call('holdCart', [[
                'variant_id' => $this->variant->id,
                'qty' => 1,
                'price_type' => PriceType::Retail->value,
            ]], [
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertDispatched('play-sound', type: SoundType::Error->value);

        // 3. Valid hold cart (client handles ActionSuccess on cart-held-successful)
        $this->actingAs($this->cashier);
        setPermissionsTeamId($this->company->id);

        Livewire::test(PosTerminal::class)
            ->call('holdCart', [[
                'variant_id' => $this->variant->id,
                'qty' => 1,
                'price_type' => PriceType::Retail->value,
            ]], [
                'payment_method' => PaymentMethod::Cash->value,
                'hold_reference' => 'Table 5',
            ])
            ->assertDispatched('cart-held-successful')
            ->assertNotDispatched('play-sound');
    }

    public function test_change_store_dispatches_error_sound_when_store_does_not_exist(): void
    {
        $this->actingAs($this->companyAdmin);
        setPermissionsTeamId($this->company->id);

        Livewire::test(PosTerminal::class)
            ->call('changeStore', 999999)
            ->assertDispatched('play-sound', type: SoundType::Error->value);
    }

    public function test_rpc_methods_do_not_dispatch_server_play_sound_events_to_avoid_double_beeps(): void
    {
        $this->actingAs($this->cashier);
        setPermissionsTeamId($this->company->id);

        $component = Livewire::test(PosTerminal::class);

        // Validation failure in createCustomer RPC
        $component->call('createCustomer', ['name' => ''])
            ->assertNotDispatched('play-sound')
            ->assertReturned(fn (array $response): bool => $response['success'] === false);

        // Validation failure in createShippingDestination RPC
        $component->call('createShippingDestination', ['name' => '', 'cost' => -5])
            ->assertNotDispatched('play-sound')
            ->assertReturned(fn (array $response): bool => $response['success'] === false);

        // Authorization failure in discardDraftInvoice RPC (cashier cannot delete_sale_invoice)
        $draft = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'created_by' => $this->cashier->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        $component->call('discardDraftInvoice', $draft->id)
            ->assertNotDispatched('play-sound')
            ->assertReturned(fn (array $response): bool => $response['success'] === false);
    }
}
