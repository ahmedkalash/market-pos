<?php

namespace Tests\Feature;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\Roles;
use App\Enums\SoundType;
use App\Exceptions\BusinessLogicException;
use App\Exceptions\InsufficientStockException;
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
use App\Services\PosCheckoutService;
use Database\Seeders\RolesAndPermissionsSeeder;
use DivisionByZeroError;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

use function Livewire\store;

class PosTerminalRunPosActionTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $store;

    private Store $otherStore;

    private User $cashier;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        $this->store = Store::factory()->create([
            'company_id' => $this->company->id,
            'is_active' => true,
            'pos_require_open_shift' => false,
            'back_office_require_open_shift' => false,
        ]);
        $this->otherStore = Store::factory()->create([
            'company_id' => $this->company->id,
            'is_active' => true,
            'pos_require_open_shift' => false,
            'back_office_require_open_shift' => false,
        ]);

        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->company->id);

        $this->cashier = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->cashier->assignRole(Roles::COMPANY_ADMIN->value);

        $category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $tax = TaxClass::factory()->create(['company_id' => $this->company->id, 'rate' => 0]);
        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'category_id' => $category->id,
            'tax_class_id' => $tax->id,
        ]);

        $this->variant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 50.00,
        ]);

        $this->actingAs($this->cashier);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function localeProvider(): array
    {
        return [
            'english' => ['en'],
            'arabic' => ['ar'],
        ];
    }

    /**
     * Invoke PosTerminal::runPosAction() directly via reflection to cover every branch and parameter combination.
     *
     * @param  array<int, string>  $permissions
     * @param  array<string, mixed>  $context
     */
    private function invokeRunPosAction(
        PosTerminal $instance,
        string $logLabel,
        string $failureTitle,
        \Closure $callback,
        array $permissions = [],
        bool $requireStore = true,
        array $context = [],
        bool $dispatchErrorSound = true,
        ?\Closure $onBusinessLogicException = null,
    ): void {
        $method = new ReflectionMethod(PosTerminal::class, 'runPosAction');

        $method->invoke(
            $instance,
            $logLabel,
            $failureTitle,
            $callback,
            $permissions,
            $requireStore,
            $context,
            $dispatchErrorSound,
            $onBusinessLogicException,
        );
    }

    private function invokeHasActiveStore(
        PosTerminal $instance,
        ?string $title = null,
        ?string $body = null,
        bool $sendNotification = true,
        bool $dispatchErrorSound = false,
    ): bool {
        $method = new ReflectionMethod(PosTerminal::class, 'hasActiveStore');

        /** @var bool */
        return $method->invoke($instance, $title, $body, $sendNotification, $dispatchErrorSound);
    }

    private function assertQueuedErrorSound(PosTerminal $instance): void
    {
        $dispatched = store($instance)->get('dispatched', []);
        $matched = collect($dispatched)->contains(
            static function ($event): bool {
                $payload = $event->serialize();

                return ($payload['name'] ?? null) === 'play-sound'
                    && ($payload['params']['type'] ?? null) === SoundType::Error->value;
            }
        );

        $this->assertTrue($matched, 'Expected play-sound (error) event to be queued on the Livewire component.');
        store($instance)->set('dispatched', []);
    }

    private function assertNoQueuedSounds(PosTerminal $instance): void
    {
        $dispatched = store($instance)->get('dispatched', []);
        $hasSound = collect($dispatched)->contains(
            static fn ($event): bool => ($event->serialize()['name'] ?? null) === 'play-sound'
        );

        $this->assertFalse($hasSound, 'Expected no play-sound event to be queued on the Livewire component.');
        store($instance)->set('dispatched', []);
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function createUserWithPermissions(array $permissions, ?int $storeId = null): User
    {
        auth()->logout();
        setPermissionsTeamId($this->company->id);

        /** @var User $user */
        $user = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $storeId,
            'is_active' => true,
        ]);

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        return $user;
    }

    #[DataProvider('localeProvider')]
    public function test_run_pos_action_direct_authorization_store_guard_and_has_active_store_matrix(string $locale): void
    {
        App::setLocale($locale);
        $failureTitle = 'Action Matrix Failure';

        // 1. Empty permissions succeed when user can access POS and active store is present
        $component = Livewire::test(PosTerminal::class);
        $executed = false;
        $this->invokeRunPosAction(
            $component->instance(),
            'POS Empty Perm Action',
            $failureTitle,
            function () use (&$executed): void {
                $executed = true;
            },
            permissions: [],
        );
        $this->assertTrue($executed);

        // 2. Multi-permission gate succeeds only when all permissions are held
        $executed = false;
        $this->invokeRunPosAction(
            $component->instance(),
            'POS Multi Perm Action',
            $failureTitle,
            function () use (&$executed): void {
                $executed = true;
            },
            permissions: ['create_sale_invoice', 'finalize_sale_invoice'],
        );
        $this->assertTrue($executed);

        // 3. Unauthorized with dispatchErrorSound: false sends notification WITHOUT sound
        $partialUser = $this->createUserWithPermissions(['access_pos', 'create_sale_invoice'], $this->store->id);
        $this->actingAs($partialUser);
        setPermissionsTeamId($this->company->id);

        $partialComponent = Livewire::test(PosTerminal::class);
        $executed = false;
        $this->invokeRunPosAction(
            $partialComponent->instance(),
            'POS Missing Second Perm',
            $failureTitle,
            function () use (&$executed): void {
                $executed = true;
            },
            permissions: ['create_sale_invoice', 'finalize_sale_invoice'],
            dispatchErrorSound: false,
        );
        $this->assertFalse($executed);
        $partialComponent
            ->assertNotDispatched('play-sound')
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title($failureTitle)
                    ->body(__('pos.unauthorized_action'))
            );

        // 4. Missing first permission with dispatchErrorSound: true sends notification AND error sound
        $executed = false;
        $this->invokeRunPosAction(
            $partialComponent->instance(),
            'POS Missing First Perm',
            $failureTitle,
            function () use (&$executed): void {
                $executed = true;
            },
            permissions: ['delete_sale_invoice', 'create_sale_invoice'],
            dispatchErrorSound: true,
        );
        $this->assertFalse($executed);
        $partialComponent->assertNotified(
            Notification::make()
                ->danger()
                ->title($failureTitle)
                ->body(__('pos.unauthorized_action'))
        );
        $this->assertQueuedErrorSound($partialComponent->instance());

        // 5. Revoking access_pos mid-session blocks even when action permission itself is still held
        $partialUser->revokePermissionTo('access_pos');
        $partialUser->unsetRelation('permissions')->unsetRelation('roles');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $executed = false;
        $this->invokeRunPosAction(
            $partialComponent->instance(),
            'POS Revoked Access',
            $failureTitle,
            function () use (&$executed): void {
                $executed = true;
            },
            permissions: ['create_sale_invoice'],
        );
        $this->assertFalse($executed);
        $partialComponent->assertNotified(
            Notification::make()
                ->danger()
                ->title($failureTitle)
                ->body(__('pos.unauthorized_action'))
        );
        $this->assertQueuedErrorSound($partialComponent->instance());

        // 6. Company-level admin with storeId === null: requireStore true vs false + hasActiveStore() variants
        $companyAdminRole = Role::where('company_id', $this->company->id)
            ->where('name', Roles::COMPANY_ADMIN->value)
            ->firstOrFail();

        $admin = $this->createUserWithPermissions([], null);
        $admin->assignRole($companyAdminRole);
        $this->actingAs($admin);
        setPermissionsTeamId($this->company->id);

        $noStoreComponent = Livewire::test(PosTerminal::class)->assertSet('storeId', null);

        // 6a. requireStore: true & dispatchErrorSound: false -> blocks quietly (no sound), sends failureTitle + select_store_first body
        $executed = false;
        $this->invokeRunPosAction(
            $noStoreComponent->instance(),
            'POS Require Store Silent Sound',
            $failureTitle,
            function () use (&$executed): void {
                $executed = true;
            },
            permissions: ['create_sale_invoice'],
            requireStore: true,
            dispatchErrorSound: false,
        );
        $this->assertFalse($executed);
        $noStoreComponent->assertNotified(
            Notification::make()
                ->danger()
                ->title($failureTitle)
                ->body(__('pos.select_store_first'))
        );
        $this->assertNoQueuedSounds($noStoreComponent->instance());

        // 6b. requireStore: true & dispatchErrorSound: true -> blocks with error sound
        $this->invokeRunPosAction(
            $noStoreComponent->instance(),
            'POS Require Store With Sound',
            $failureTitle,
            function () use (&$executed): void {
                $executed = true;
            },
            permissions: ['create_sale_invoice'],
            requireStore: true,
            dispatchErrorSound: true,
        );
        $this->assertFalse($executed);
        $noStoreComponent->assertNotified(
            Notification::make()
                ->danger()
                ->title($failureTitle)
                ->body(__('pos.select_store_first'))
        );
        $this->assertQueuedErrorSound($noStoreComponent->instance());

        // 6c. requireStore: false executes callback even when storeId === null
        $executedWithNullStore = false;
        $this->invokeRunPosAction(
            $noStoreComponent->instance(),
            'POS Optional Store',
            $failureTitle,
            function () use (&$executedWithNullStore): void {
                $executedWithNullStore = true;
            },
            permissions: ['create_sale_invoice'],
            requireStore: false,
        );
        $this->assertTrue($executedWithNullStore);

        // 6d. Direct hasActiveStore() combinations (silent false, default title, active true)
        $this->assertFalse($this->invokeHasActiveStore(
            $noStoreComponent->instance(),
            sendNotification: false,
            dispatchErrorSound: false,
        ));
        $this->assertNoQueuedSounds($noStoreComponent->instance());

        $this->assertFalse($this->invokeHasActiveStore(
            $noStoreComponent->instance(),
            title: null,
            body: null,
            sendNotification: true,
            dispatchErrorSound: false,
        ));
        $noStoreComponent->assertNotified(
            Notification::make()
                ->danger()
                ->title(__('pos.select_store_first'))
        );
        $this->assertNoQueuedSounds($noStoreComponent->instance());

        $this->actingAs($this->cashier);
        setPermissionsTeamId($this->company->id);
        $activeStoreComponent = Livewire::test(PosTerminal::class);
        $this->assertTrue($this->invokeHasActiveStore($activeStoreComponent->instance(), dispatchErrorSound: true));
        $this->assertNoQueuedSounds($activeStoreComponent->instance());
    }

    #[DataProvider('localeProvider')]
    public function test_run_pos_action_direct_business_logic_exception_conflict_and_sound_paths(string $locale): void
    {
        App::setLocale($locale);
        Log::spy();
        Exceptions::fake();

        $component = Livewire::test(PosTerminal::class);

        // 1. Non-conflict BusinessLogicException with dispatchErrorSound: true -> hook runs, no Log::warning, no report, sound plays
        $nonConflict = new InsufficientStockException($this->variant, 5, 2);
        $hookCalledWith = null;

        $this->invokeRunPosAction(
            $component->instance(),
            'POS Non-Conflict Action',
            'Generic Fallback Title',
            function () use ($nonConflict): void {
                throw $nonConflict;
            },
            dispatchErrorSound: true,
            onBusinessLogicException: function (BusinessLogicException $e) use (&$hookCalledWith): void {
                $hookCalledWith = $e;
            },
        );

        $this->assertSame($nonConflict, $hookCalledWith);
        $component->assertNotified(
            Notification::make()
                ->danger()
                ->title($nonConflict->getTitle())
                ->body($nonConflict->getMessage())
        );
        $this->assertQueuedErrorSound($component->instance());
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
        Exceptions::assertNotReported(InsufficientStockException::class);

        // 2. Conflict BusinessLogicException with dispatchErrorSound: false -> merges context ($context overrides $e->context()), logs warning, no sound
        $conflictException = (new class(title: 'Custom Conflict Title', message: 'Conflict domain body') extends BusinessLogicException {})
            ->asConflict()
            ->withContext(['draft_invoice_id' => 111, 'source' => 'exception']);

        $hookCalledWith = null;
        $this->invokeRunPosAction(
            $component->instance(),
            'POS Conflict Action',
            'Unused Fallback Title',
            function () use ($conflictException): void {
                throw $conflictException;
            },
            context: ['draft_invoice_id' => 999, 'extra_key' => 'caller-trace'],
            dispatchErrorSound: false,
            onBusinessLogicException: function (BusinessLogicException $e) use (&$hookCalledWith): void {
                $hookCalledWith = $e;
            },
        );

        $this->assertSame($conflictException, $hookCalledWith);
        $component->assertNotified(
            Notification::make()
                ->danger()
                ->title('Custom Conflict Title')
                ->body('Conflict domain body')
        );
        $this->assertNoQueuedSounds($component->instance());

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(function (string $message, array $ctx) use ($conflictException): bool {
                return $message === 'POS Conflict Action Conflict'
                    && ($ctx['company_id'] ?? null) === $this->company->id
                    && ($ctx['store_id'] ?? null) === $this->store->id
                    && ($ctx['user_id'] ?? null) === $this->cashier->id
                    && ($ctx['exception'] ?? null) === $conflictException::class
                    && ($ctx['message'] ?? null) === 'Conflict domain body'
                    && ($ctx['source'] ?? null) === 'exception'
                    && ($ctx['draft_invoice_id'] ?? null) === 999
                    && ($ctx['extra_key'] ?? null) === 'caller-trace';
            });
        Log::shouldNotHaveReceived('error');
        Exceptions::assertNotReported($conflictException::class);
    }

    #[DataProvider('localeProvider')]
    public function test_run_pos_action_direct_validation_exception_paths(string $locale): void
    {
        App::setLocale($locale);
        Log::spy();
        Exceptions::fake();

        $failureTitle = 'Action Execution Failed';
        $component = Livewire::test(PosTerminal::class);

        $hookCalled = false;
        $this->invokeRunPosAction(
            $component->instance(),
            'POS Validation Silent Sound',
            $failureTitle,
            function (): void {
                throw ValidationException::withMessages([
                    'qty' => ['First validation problem', 'Second problem'],
                ]);
            },
            dispatchErrorSound: false,
            onBusinessLogicException: function () use (&$hookCalled): void {
                $hookCalled = true;
            },
        );
        $this->assertFalse($hookCalled);
        $component->assertNotified(
            Notification::make()
                ->danger()
                ->title($failureTitle)
                ->body('First validation problem')
        );
        $this->assertNoQueuedSounds($component->instance());

        $this->invokeRunPosAction(
            $component->instance(),
            'POS Validation With Sound',
            $failureTitle,
            function (): void {
                throw ValidationException::withMessages([
                    'amount' => ['Invalid decimal precision'],
                ]);
            },
            dispatchErrorSound: true,
        );
        $component->assertNotified(
            Notification::make()
                ->danger()
                ->title($failureTitle)
                ->body('Invalid decimal precision')
        );
        $this->assertQueuedErrorSound($component->instance());
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
        Exceptions::assertNotReported(ValidationException::class);
    }

    #[DataProvider('localeProvider')]
    public function test_run_pos_action_direct_unexpected_throwable_paths(string $locale): void
    {
        App::setLocale($locale);
        Log::spy();
        Exceptions::fake();

        $failureTitle = 'Action Execution Failed';
        $component = Livewire::test(PosTerminal::class);

        // 1. Unexpected RuntimeException with dispatchErrorSound: true -> reports, logs error with merged context, masks toast
        $secretError = 'PDO deadlock details must never reach cashier';
        $hookCalled = false;

        $this->invokeRunPosAction(
            $component->instance(),
            'POS Runtime Crash',
            $failureTitle,
            function () use ($secretError): void {
                throw new RuntimeException($secretError);
            },
            context: ['trace_tag' => 'checkout-step'],
            dispatchErrorSound: true,
            onBusinessLogicException: function () use (&$hookCalled): void {
                $hookCalled = true;
            },
        );

        $this->assertFalse($hookCalled);
        $component->assertNotified(
            Notification::make()
                ->danger()
                ->title($failureTitle)
                ->body(__('pos.unexpected_error'))
        );
        $this->assertQueuedErrorSound($component->instance());
        Exceptions::assertReported(RuntimeException::class);
        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(function (string $message, array $ctx) use ($secretError): bool {
                return $message === 'POS Runtime Crash Failed'
                    && ($ctx['company_id'] ?? null) === $this->company->id
                    && ($ctx['store_id'] ?? null) === $this->store->id
                    && ($ctx['user_id'] ?? null) === $this->cashier->id
                    && ($ctx['exception'] ?? null) === RuntimeException::class
                    && ($ctx['error'] ?? null) === $secretError
                    && ($ctx['trace_tag'] ?? null) === 'checkout-step';
            });

        // 2. Unexpected Error (DivisionByZeroError) with dispatchErrorSound: false and requireStore: false
        $companyAdminRole = Role::where('company_id', $this->company->id)
            ->where('name', Roles::COMPANY_ADMIN->value)
            ->firstOrFail();
        $admin = $this->createUserWithPermissions([], null);
        $admin->assignRole($companyAdminRole);
        $this->actingAs($admin);
        setPermissionsTeamId($this->company->id);

        $adminComponent = Livewire::test(PosTerminal::class)->assertSet('storeId', null);

        $this->invokeRunPosAction(
            $adminComponent->instance(),
            'POS Arithmetic Crash',
            $failureTitle,
            function (): void {
                throw new DivisionByZeroError('Zero divisor in action');
            },
            requireStore: false,
            context: ['new_store_id' => 77],
            dispatchErrorSound: false,
        );

        $adminComponent->assertNotified(
            Notification::make()
                ->danger()
                ->title($failureTitle)
                ->body(__('pos.unexpected_error'))
        );
        $this->assertNoQueuedSounds($adminComponent->instance());
        Exceptions::assertReported(DivisionByZeroError::class);
        Log::shouldHaveReceived('error')->twice();
        Log::shouldHaveReceived('error')
            ->withArgs(function (string $message, array $ctx): bool {
                return $message === 'POS Arithmetic Crash Failed'
                    && array_key_exists('store_id', $ctx)
                    && $ctx['store_id'] === null
                    && ($ctx['new_store_id'] ?? null) === 77
                    && ($ctx['exception'] ?? null) === DivisionByZeroError::class;
            });
    }

    #[DataProvider('localeProvider')]
    public function test_live_run_pos_action_callers_cover_permissions_unexpected_errors_and_state_sync(string $locale): void
    {
        App::setLocale($locale);
        $cart = [[
            'variant_id' => $this->variant->id,
            'qty' => 1,
            'price_type' => 'retail',
        ]];

        // 1. User with update_sale_invoice + finalize_sale_invoice (NO create_sale_invoice) CAN finalize an existing draft
        $updateFinalizer = $this->createUserWithPermissions(
            ['access_pos', 'update_sale_invoice', 'finalize_sale_invoice'],
            $this->store->id
        );
        $this->actingAs($updateFinalizer);
        setPermissionsTeamId($this->company->id);

        // Hold draft as admin first (consume the hold notification cleanly so subsequent assertions see only their own)
        $this->actingAs($this->cashier);
        $holdComponent = Livewire::test(PosTerminal::class);
        $holdComponent->call('holdCart', $cart, ['payment_method' => 'cash', 'hold_reference' => 'For Updater'])
            ->assertDispatched('cart-held-successful');
        $draft = SaleInvoice::query()->filterByStore($this->store->id)->draft()->firstOrFail();
        $holdComponent->assertNotified(
            Notification::make()
                ->success()
                ->title(__('pos.cart_held_success'))
                ->body(__('pos.draft_invoice_created', ['number' => $draft->invoice_number]))
        );

        $this->actingAs($updateFinalizer);
        setPermissionsTeamId($this->company->id);
        $updaterComponent = Livewire::test(PosTerminal::class);

        // Creating a brand-new sale or hold WITHOUT draft_invoice_id must be blocked for update-only user
        $updaterComponent->call('processCheckout', $cart, ['payment_method' => 'cash'])
            ->assertNotDispatched('checkout-successful')
            ->assertDispatched('play-sound', type: SoundType::Error->value)
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('pos.checkout_failed'))
                    ->body(__('pos.unauthorized_action'))
            );

        $updaterComponent->call('holdCart', $cart, ['payment_method' => 'cash'])
            ->assertNotDispatched('cart-held-successful')
            ->assertDispatched('play-sound', type: SoundType::Error->value)
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('pos.cart_hold_failed'))
                    ->body(__('pos.unauthorized_action'))
            );

        // Finalizing WITH draft_invoice_id succeeds because update_sale_invoice + finalize_sale_invoice are held
        $updaterComponent->call('processCheckout', $cart, [
            'payment_method' => 'cash',
            'draft_invoice_id' => $draft->id,
        ])
            ->assertDispatched('checkout-successful')
            ->assertNotified(
                Notification::make()
                    ->success()
                    ->title(__('pos.checkout_success'))
            );

        // 2. holdCart unexpected exception logs exact caller context, reports, masks toast, plays sound
        $this->actingAs($this->cashier);
        setPermissionsTeamId($this->company->id);

        Log::spy();
        Exceptions::fake();

        $mock = Mockery::mock(PosCheckoutService::class)->makePartial();
        $mock->shouldReceive('holdCart')->once()->andThrow(new RuntimeException('SQL hold connection drop'));
        $this->instance(PosCheckoutService::class, $mock);

        Livewire::test(PosTerminal::class)
            ->call('holdCart', $cart, ['payment_method' => 'cash', 'draft_invoice_id' => $draft->id])
            ->assertNotDispatched('cart-held-successful')
            ->assertDispatched('play-sound', type: SoundType::Error->value)
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('pos.cart_hold_failed'))
                    ->body(__('pos.unexpected_error'))
            );

        Exceptions::assertReported(RuntimeException::class);
        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(function (string $message, array $ctx) use ($draft): bool {
                return $message === 'POS Hold Cart Failed'
                    && ($ctx['draft_invoice_id'] ?? null) === $draft->id
                    && ($ctx['cart_count'] ?? null) === 1
                    && ($ctx['error'] ?? null) === 'SQL hold connection drop';
            });

        // 3. changeStore ignores store-level user silently and masks unexpected DB failures for company-level admin
        $storeLevelUser = $this->createUserWithPermissions(['access_pos'], $this->store->id);
        $this->actingAs($storeLevelUser);
        setPermissionsTeamId($this->company->id);

        Livewire::test(PosTerminal::class)
            ->call('changeStore', $this->otherStore->id)
            ->assertNoRedirect()
            ->assertNotDispatched('play-sound');

        $companyAdminRole = Role::where('company_id', $this->company->id)
            ->where('name', Roles::COMPANY_ADMIN->value)
            ->firstOrFail();
        $admin = $this->createUserWithPermissions([], null);
        $admin->assignRole($companyAdminRole);
        $this->actingAs($admin);
        setPermissionsTeamId($this->company->id);

        $adminComponent = Livewire::test(PosTerminal::class)->assertSet('storeId', null);

        Store::addGlobalScope('simulate_store_lookup_failure', function (Builder $builder): void {
            throw new RuntimeException('Simulated Store query failure');
        });

        try {
            $adminComponent->call('changeStore', $this->otherStore->id)
                ->assertNoRedirect()
                ->assertDispatched('play-sound', type: SoundType::Error->value)
                ->assertNotified(
                    Notification::make()
                        ->danger()
                        ->title(__('pos.store_switch_failed'))
                        ->body(__('pos.unexpected_error'))
                );
        } finally {
            Store::withoutGlobalScope('simulate_store_lookup_failure');
            // Reset closures on Store static global scopes if any remain by clearing the boot registry entry via reflection not needed since withoutGlobalScope only affects builder, so clear directly:
            $ref = new \ReflectionProperty(Model::class, 'globalScopes');
            $scopes = $ref->getValue();
            unset($scopes[Store::class]['simulate_store_lookup_failure']);
            $ref->setValue(null, $scopes);
        }

        Exceptions::assertReported(RuntimeException::class);
        Log::shouldHaveReceived('error')->twice();
        Log::shouldHaveReceived('error')
            ->withArgs(function (string $message, array $ctx): bool {
                return $message === 'POS Change Store Failed'
                    && array_key_exists('store_id', $ctx)
                    && $ctx['store_id'] === null
                    && ($ctx['new_store_id'] ?? null) === $this->otherStore->id
                    && ($ctx['error'] ?? null) === 'Simulated Store query failure';
            });
    }
}
