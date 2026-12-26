<?php

namespace Tests\Feature;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\CashMovementType;
use App\Enums\Roles;
use App\Enums\SaleInvoiceStatus;
use App\Exceptions\BusinessLogicException;
use App\Exceptions\DraftInvoiceUnavailableException;
use App\Exceptions\SaleInvoiceException;
use App\Filament\Pages\PosTerminal;
use App\Models\CashMovement;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Services\CashShiftService;
use App\Services\PosCheckoutService;
use App\Support\RpcResponse;
use Database\Seeders\RolesAndPermissionsSeeder;
use DivisionByZeroError;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PosTerminalRunPosRpcTest extends TestCase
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

        $this->variant = ProductVariant::factory()->withStock(15)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 50.00,
        ]);

        ProductBarcode::create([
            'product_variant_id' => $this->variant->id,
            'barcode' => '6281009998881',
        ]);

        $this->actingAs($this->cashier);
    }

    /**
     * Invoke PosTerminal::runPosRpc() directly for exhaustive branch and parameter-matrix testing.
     *
     * @param  array<int, string>  $permissions
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function invokeRunPosRpc(
        PosTerminal $instance,
        string $logLabel,
        array $permissions,
        \Closure $callback,
        ?string $failureTitle = null,
        bool $requireStore = true,
        bool $notifyOnError = false,
        array $context = [],
        ?\Closure $onBusinessLogicException = null,
    ): array {
        $method = new ReflectionMethod(PosTerminal::class, 'runPosRpc');

        /** @var array<string, mixed> */
        return $method->invoke(
            $instance,
            $logLabel,
            $permissions,
            $callback,
            $failureTitle,
            $requireStore,
            $notifyOnError,
            $context,
            $onBusinessLogicException,
        );
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function createUserWithPermissions(array $permissions, ?int $storeId = null): User
    {
        auth()->logout();
        setPermissionsTeamId($this->company->id);

        $role = Role::create([
            'name' => 'custom_role_'.uniqid('', true),
            'company_id' => $this->company->id,
            'guard_name' => 'web',
        ]);
        $role->syncPermissions($permissions);

        $user = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $storeId,
            'is_active' => true,
        ]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function pullSessionNotifications(): array
    {
        $notifications = array_values(session()->get('filament.notifications', []));
        session()->forget('filament.notifications');

        return $notifications;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function localeProvider(): array
    {
        return [
            'en' => ['en'],
            'ar' => ['ar'],
        ];
    }

    #[DataProvider('localeProvider')]
    public function test_run_pos_rpc_direct_authorization_store_guard_and_happy_path_combinations(string $locale): void
    {
        App::setLocale($locale);
        $this->actingAs($this->cashier);

        $instance = Livewire::test(PosTerminal::class)->instance();
        session()->forget('filament.notifications');

        // 1. Happy path with empty permissions array & rich payload
        $called = false;
        $happy = $this->invokeRunPosRpc(
            instance: $instance,
            logLabel: 'RPC Happy Empty Perms',
            permissions: [],
            callback: function () use (&$called): array {
                $called = true;

                return RpcResponse::success(data: ['count' => 3, 'tags' => ['a', 'b']]);
            },
        );

        $this->assertTrue($called);
        $this->assertSame([
            'success' => true,
            'data' => ['count' => 3, 'tags' => ['a', 'b']],
            'message' => null,
            'errors' => [],
        ], $happy);
        $this->assertSame([], $this->pullSessionNotifications());

        // 2. Multi-permission requirement: missing one permission rejects; notifyOnError toggles toast
        $partialUser = $this->createUserWithPermissions(
            permissions: ['access_pos', 'create_customer'],
            storeId: $this->store->id,
        );
        $this->actingAs($partialUser);
        $partialInstance = Livewire::test(PosTerminal::class)->instance();
        session()->forget('filament.notifications');

        $callbackRan = false;
        $silentDenied = $this->invokeRunPosRpc(
            instance: $partialInstance,
            logLabel: 'RPC Multi Perm Silent',
            permissions: ['access_pos', 'create_customer', 'delete_sale_invoice'],
            callback: function () use (&$callbackRan): array {
                $callbackRan = true;

                return RpcResponse::success();
            },
            failureTitle: 'Custom Denied Title',
            notifyOnError: false,
        );

        $this->assertFalse($callbackRan);
        $this->assertFalse($silentDenied['success']);
        $this->assertSame(__('pos.unauthorized_action'), $silentDenied['message']);
        $this->assertSame([], $this->pullSessionNotifications());

        $noisyDeniedCustomTitle = $this->invokeRunPosRpc(
            instance: $partialInstance,
            logLabel: 'RPC Multi Perm Noisy',
            permissions: ['access_pos', 'create_customer', 'delete_sale_invoice'],
            callback: static fn (): array => RpcResponse::success(),
            failureTitle: 'Custom Denied Title',
            notifyOnError: true,
        );

        $this->assertFalse($noisyDeniedCustomTitle['success']);
        $notifications = $this->pullSessionNotifications();
        $this->assertCount(1, $notifications);
        $this->assertSame('danger', $notifications[0]['status']);
        $this->assertSame('Custom Denied Title', $notifications[0]['title']);
        $this->assertSame(__('pos.unauthorized_action'), $notifications[0]['body']);

        // Null failureTitle falls back to pos.operation_failed
        $this->invokeRunPosRpc(
            instance: $partialInstance,
            logLabel: 'RPC Multi Perm Default Title',
            permissions: ['delete_sale_invoice'],
            callback: static fn (): array => RpcResponse::success(),
            failureTitle: null,
            notifyOnError: true,
        );
        $defaultTitleNotifications = $this->pullSessionNotifications();
        $this->assertCount(1, $defaultTitleNotifications);
        $this->assertSame(__('pos.operation_failed'), $defaultTitleNotifications[0]['title']);
        $this->assertSame(__('pos.unauthorized_action'), $defaultTitleNotifications[0]['body']);

        // 3. canAccess() fails when access_pos is absent even if action permission is held & permissions list is empty
        $noPosAccessUser = $this->createUserWithPermissions(
            permissions: ['create_customer', 'delete_sale_invoice'],
            storeId: $this->store->id,
        );
        $this->actingAs($noPosAccessUser);
        $noPosInstance = clone $instance;
        // Rebind page user lookup cleanly by swapping authenticated user (canAccess reads Auth::user())
        session()->forget('filament.notifications');

        $blockedByCanAccess = $this->invokeRunPosRpc(
            instance: $noPosInstance,
            logLabel: 'RPC CanAccess Gate',
            permissions: [],
            callback: static fn (): array => RpcResponse::success(),
            notifyOnError: true,
        );
        $this->assertFalse($blockedByCanAccess['success']);
        $this->assertSame(__('pos.unauthorized_action'), $blockedByCanAccess['message']);
        $gateNotifications = $this->pullSessionNotifications();
        $this->assertCount(1, $gateNotifications);
        $this->assertSame(__('pos.operation_failed'), $gateNotifications[0]['title']);

        // 4. Company Admin without selected store (storeId === null)
        auth()->logout();
        setPermissionsTeamId($this->company->id);
        $adminNoStore = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $adminNoStore->assignRole(Roles::COMPANY_ADMIN->value);
        $this->actingAs($adminNoStore);
        session()->forget($adminNoStore->posActiveStoreSessionKey());

        $noStoreInstance = Livewire::test(PosTerminal::class)->instance();
        $this->assertNull($noStoreInstance->storeId);
        session()->forget('filament.notifications');

        // 4a. requireStore: true + notifyOnError: false
        $missingStoreSilent = $this->invokeRunPosRpc(
            instance: $noStoreInstance,
            logLabel: 'RPC Store Missing Silent',
            permissions: ['access_pos'],
            callback: function () use (&$callbackRan): array {
                $callbackRan = true;

                return RpcResponse::success();
            },
            requireStore: true,
            notifyOnError: false,
        );
        $this->assertFalse($callbackRan);
        $this->assertFalse($missingStoreSilent['success']);
        $this->assertSame(__('pos.select_store_first'), $missingStoreSilent['message']);
        $this->assertSame([], $this->pullSessionNotifications());

        // 4b. requireStore: true + notifyOnError: true
        $missingStoreNoisy = $this->invokeRunPosRpc(
            instance: $noStoreInstance,
            logLabel: 'RPC Store Missing Noisy',
            permissions: ['access_pos'],
            callback: static fn (): array => RpcResponse::success(),
            failureTitle: 'Ignored By Store Guard',
            requireStore: true,
            notifyOnError: true,
        );
        $this->assertFalse($missingStoreNoisy['success']);
        $storeNotifications = $this->pullSessionNotifications();
        $this->assertCount(1, $storeNotifications);
        $this->assertSame('danger', $storeNotifications[0]['status']);
        $this->assertSame(__('pos.select_store_first'), $storeNotifications[0]['title']);

        // 4c. requireStore: false bypasses storeId === null and runs callback
        $storeOptional = $this->invokeRunPosRpc(
            instance: $noStoreInstance,
            logLabel: 'RPC Store Optional',
            permissions: ['create_customer'],
            callback: static fn (): array => RpcResponse::success(data: ['ok' => true]),
            requireStore: false,
            notifyOnError: true,
        );
        $this->assertTrue($storeOptional['success']);
        $this->assertSame(['ok' => true], $storeOptional['data']);
        $this->assertSame([], $this->pullSessionNotifications());
    }

    #[DataProvider('localeProvider')]
    public function test_run_pos_rpc_direct_business_logic_exception_non_conflict_conflict_hooks_and_titles(string $locale): void
    {
        App::setLocale($locale);
        $this->actingAs($this->cashier);
        $instance = Livewire::test(PosTerminal::class)->instance();

        Log::spy();
        Exceptions::fake();
        session()->forget('filament.notifications');

        // 1. Non-conflict BusinessLogicException (with custom context + hook + notifyOnError: false)
        $hookReceived = null;
        $nonConflict = SaleInvoiceException::variantWrongStore(variantId: 77, storeId: $this->otherStore->id);
        $this->assertFalse($nonConflict->isConflict());

        $silentRes = $this->invokeRunPosRpc(
            instance: $instance,
            logLabel: 'RPC NonConflict Silent',
            permissions: ['access_pos'],
            callback: static function () use ($nonConflict): array {
                throw $nonConflict;
            },
            failureTitle: 'Custom RPC Failure',
            notifyOnError: false,
            onBusinessLogicException: static function (BusinessLogicException $e) use (&$hookReceived): void {
                $hookReceived = $e;
            },
        );

        $this->assertSame($nonConflict, $hookReceived);
        $this->assertFalse($silentRes['success']);
        $this->assertSame($nonConflict->getMessage(), $silentRes['message']);
        $this->assertSame([], $this->pullSessionNotifications());
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
        Exceptions::assertNothingReported();

        // 2. Non-conflict with notifyOnError: true & explicit failureTitle
        $this->invokeRunPosRpc(
            instance: $instance,
            logLabel: 'RPC NonConflict Noisy Explicit',
            permissions: ['access_pos'],
            callback: static function () use ($nonConflict): array {
                throw $nonConflict;
            },
            failureTitle: 'Explicit Override Title',
            notifyOnError: true,
        );
        $notifsExplicit = $this->pullSessionNotifications();
        $this->assertCount(1, $notifsExplicit);
        $this->assertSame('danger', $notifsExplicit[0]['status']);
        $this->assertSame('Explicit Override Title', $notifsExplicit[0]['title']);
        $this->assertSame($nonConflict->getMessage(), $notifsExplicit[0]['body']);

        // 3. Non-conflict with notifyOnError: true & null failureTitle -> falls back to $e->getTitle()
        $this->invokeRunPosRpc(
            instance: $instance,
            logLabel: 'RPC NonConflict Noisy NullTitle',
            permissions: ['access_pos'],
            callback: static function () use ($nonConflict): array {
                throw $nonConflict;
            },
            failureTitle: null,
            notifyOnError: true,
        );
        $notifsFallback = $this->pullSessionNotifications();
        $this->assertCount(1, $notifsFallback);
        $this->assertSame($nonConflict->getTitle(), $notifsFallback[0]['title']);
        $this->assertSame($nonConflict->getMessage(), $notifsFallback[0]['body']);
        Log::shouldNotHaveReceived('warning');

        // 4. Conflict BusinessLogicException merges tenant context + $e->context() + caller $context
        $conflictHookRan = false;
        $conflict = DraftInvoiceUnavailableException::alreadySettled()->withContext([
            'draft_source' => 'exception',
            'shared_key' => 'from_exception',
        ]);

        $conflictRes = $this->invokeRunPosRpc(
            instance: $instance,
            logLabel: 'RPC Conflict Test',
            permissions: ['access_pos'],
            callback: static function () use ($conflict): array {
                throw $conflict;
            },
            failureTitle: null,
            notifyOnError: true,
            context: [
                'invoice_id' => 505,
                'shared_key' => 'from_caller_override',
            ],
            onBusinessLogicException: static function () use (&$conflictHookRan): void {
                $conflictHookRan = true;
            },
        );

        $this->assertTrue($conflictHookRan);
        $this->assertFalse($conflictRes['success']);
        $this->assertSame($conflict->getMessage(), $conflictRes['message']);

        $conflictNotifs = $this->pullSessionNotifications();
        $this->assertCount(1, $conflictNotifs);
        $this->assertSame($conflict->getTitle(), $conflictNotifs[0]['title']);
        $this->assertSame($conflict->getMessage(), $conflictNotifs[0]['body']);

        Exceptions::assertNothingReported();
        Log::shouldNotHaveReceived('error');
        Log::shouldHaveReceived('warning')
            ->withArgs(function (string $msg, array $ctx) use ($conflict): bool {
                return $msg === 'RPC Conflict Test Conflict'
                    && ($ctx['company_id'] ?? null) === $this->company->id
                    && ($ctx['store_id'] ?? null) === $this->store->id
                    && ($ctx['user_id'] ?? null) === $this->cashier->id
                    && ($ctx['exception'] ?? null) === DraftInvoiceUnavailableException::class
                    && ($ctx['message'] ?? null) === $conflict->getMessage()
                    && ($ctx['draft_source'] ?? null) === 'exception'
                    && ($ctx['invoice_id'] ?? null) === 505
                    && ($ctx['shared_key'] ?? null) === 'from_caller_override';
            })
            ->once();
    }

    #[DataProvider('localeProvider')]
    public function test_run_pos_rpc_direct_validation_exception_and_unexpected_throwable_paths(string $locale): void
    {
        App::setLocale($locale);
        $this->actingAs($this->cashier);
        $instance = Livewire::test(PosTerminal::class)->instance();

        Log::spy();
        Exceptions::fake();
        session()->forget('filament.notifications');

        // 1. ValidationException thrown via ->validate() (single & multi-field rules) even with notifyOnError: true
        $validationRes = $this->invokeRunPosRpc(
            instance: $instance,
            logLabel: 'RPC Validation Thrown',
            permissions: ['access_pos'],
            callback: static function (): array {
                validator(
                    ['name' => '', 'amount' => 'not-a-number', 'email' => 'bad-email'],
                    [
                        'name' => ['required', 'string', 'min:3'],
                        'amount' => ['required', 'numeric', 'min:1'],
                        'email' => ['nullable', 'email'],
                    ],
                    [
                        'name.required' => 'Custom name required',
                        'amount.numeric' => 'Amount must be numeric',
                        'email.email' => 'Invalid email given',
                    ]
                )->validate();

                return RpcResponse::success();
            },
            failureTitle: 'Should Not Notify On Validation',
            notifyOnError: true,
            context: ['trace_tag' => 'validation-case'],
        );

        $this->assertFalse($validationRes['success']);
        $this->assertNull($validationRes['data']);
        $this->assertSame('Custom name required', $validationRes['message']);
        $this->assertArrayHasKey('name', $validationRes['errors']);
        $this->assertArrayHasKey('amount', $validationRes['errors']);
        $this->assertArrayHasKey('email', $validationRes['errors']);
        $this->assertSame(['Custom name required'], $validationRes['errors']['name']);
        $this->assertSame(['Amount must be numeric'], $validationRes['errors']['amount']);
        $this->assertSame(['Invalid email given'], $validationRes['errors']['email']);
        $this->assertSame([], $this->pullSessionNotifications());
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
        Exceptions::assertNothingReported();

        // 2. Unexpected RuntimeException with notifyOnError: false masks message, logs error, reports, no toast
        $secretDbError = 'SQLSTATE[42S22]: Column not found: secret_column';
        $silentThrowRes = $this->invokeRunPosRpc(
            instance: $instance,
            logLabel: 'RPC Silent Crash',
            permissions: ['access_pos'],
            callback: static function () use ($secretDbError): array {
                throw new RuntimeException($secretDbError);
            },
            failureTitle: 'Ignored When Silent',
            notifyOnError: false,
            context: ['attempt' => 1],
        );

        $this->assertFalse($silentThrowRes['success']);
        $this->assertSame(__('pos.unexpected_error'), $silentThrowRes['message']);
        $this->assertStringNotContainsString($secretDbError, (string) $silentThrowRes['message']);
        $this->assertSame([], $this->pullSessionNotifications());
        Exceptions::assertReported(RuntimeException::class);
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'RPC Silent Crash Failed'
                && ($ctx['company_id'] ?? null) === $this->company->id
                && ($ctx['store_id'] ?? null) === $this->store->id
                && ($ctx['user_id'] ?? null) === $this->cashier->id
                && ($ctx['exception'] ?? null) === RuntimeException::class
                && ($ctx['error'] ?? null) === $secretDbError
                && ($ctx['attempt'] ?? null) === 1
                && is_string($ctx['trace'] ?? null))
            ->once();

        // 3. Unexpected Error (\DivisionByZeroError extends \Error implements \Throwable) with notifyOnError: true + explicit title & null fallback
        $errorNoisyExplicit = $this->invokeRunPosRpc(
            instance: $instance,
            logLabel: 'RPC Error Crash Explicit',
            permissions: ['access_pos'],
            callback: static function (): array {
                throw new DivisionByZeroError('Internal division by zero');
            },
            failureTitle: 'Math Crash Title',
            notifyOnError: true,
            context: ['attempt' => 2],
        );

        $this->assertFalse($errorNoisyExplicit['success']);
        $this->assertSame(__('pos.unexpected_error'), $errorNoisyExplicit['message']);
        $explicitNotifs = $this->pullSessionNotifications();
        $this->assertCount(1, $explicitNotifs);
        $this->assertSame('danger', $explicitNotifs[0]['status']);
        $this->assertSame('Math Crash Title', $explicitNotifs[0]['title']);
        $this->assertSame(__('pos.unexpected_error'), $explicitNotifs[0]['body']);
        Exceptions::assertReported(DivisionByZeroError::class);

        $this->invokeRunPosRpc(
            instance: $instance,
            logLabel: 'RPC Error Crash NullTitle',
            permissions: ['access_pos'],
            callback: static function (): array {
                throw new DivisionByZeroError('Second zero division');
            },
            failureTitle: null,
            notifyOnError: true,
        );
        $nullTitleNotifs = $this->pullSessionNotifications();
        $this->assertCount(1, $nullTitleNotifs);
        $this->assertSame(__('pos.operation_failed'), $nullTitleNotifs[0]['title']);
        $this->assertSame(__('pos.unexpected_error'), $nullTitleNotifs[0]['body']);
    }

    public function test_all_pos_rpcs_enforce_permissions_and_respect_notify_on_error_flag_for_unauthorized_calls(): void
    {
        $draft = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        // 1. User has ONLY 'access_pos': can reach page, blocked from action-specific RPCs
        $posOnlyUser = $this->createUserWithPermissions(
            permissions: ['access_pos'],
            storeId: $this->store->id,
        );
        $this->actingAs($posOnlyUser);

        // Silent (notifyOnError: false) RPCs return unauthorized_action WITHOUT Filament toast
        Livewire::test(PosTerminal::class)
            ->call('createCustomer', ['name' => 'Blocked Buyer'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'))
            ->assertNotNotified()
            ->call('createShippingDestination', ['name' => 'Blocked Zone', 'cost' => 15])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'))
            ->assertNotNotified()
            ->call('openCashShift', ['opening_float' => 100])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'))
            ->assertNotNotified()
            ->call('recordCashMovement', ['type' => CashMovementType::CashIn->value, 'amount' => 10, 'reason' => 'Test'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'))
            ->assertNotNotified()
            ->call('closeCashShift', ['actual_cash' => 100])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'))
            ->assertNotNotified()
            ->call('lookupReturnableInvoice', 'SI-2026-00001')
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'))
            ->assertNotNotified()
            ->call('getRecentReturnableInvoices')
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'))
            ->assertNotNotified();

        $this->assertSame(0, Customer::query()->where('name', 'Blocked Buyer')->count());

        // Noisy (notifyOnError: true) discardDraftInvoice sends danger toast with exact failureTitle + unauthorized body
        session()->forget('filament.notifications');
        Livewire::test(PosTerminal::class)
            ->call('discardDraftInvoice', $draft->id)
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'))
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('pos.draft_discard_failed'))
                    ->body(__('pos.unauthorized_action'))
            );

        $this->assertModelExists($draft);

        // 2. Revoking 'access_pos' mid-session blocks even users holding specific action permissions
        $directUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        setPermissionsTeamId($this->company->id);
        $directUser->givePermissionTo(['access_pos', 'create_customer', 'delete_sale_invoice', 'create_sale_return']);
        $this->actingAs($directUser);

        $component = Livewire::test(PosTerminal::class);
        $directUser->revokePermissionTo('access_pos');
        $directUser->unsetRelation('permissions')->unsetRelation('roles');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $component
            ->call('scanBarcode', '6281009998881')
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'))
            ->assertNotNotified()
            ->call('createCustomer', ['name' => 'No Access Pos Customer'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'))
            ->assertNotNotified()
            ->call('lookupReturnableInvoice', 'SI-2026-00001')
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'))
            ->assertNotNotified()
            ->call('getHeldInvoices')
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'))
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('pos.held_invoices_load_failed'))
                    ->body(__('pos.unauthorized_action'))
            )
            ->call('fetchDraftInvoice', $draft->id)
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'))
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('pos.draft_resume_failed'))
                    ->body(__('pos.unauthorized_action'))
            )
            ->call('discardDraftInvoice', $draft->id)
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'))
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('pos.draft_discard_failed'))
                    ->body(__('pos.unauthorized_action'))
            );

        $this->assertSame(0, Customer::query()->where('name', 'No Access Pos Customer')->count());
        $this->assertModelExists($draft);
    }

    public function test_missing_store_enforces_require_store_flag_and_notifications_across_all_pos_rpcs(): void
    {
        auth()->logout();
        setPermissionsTeamId($this->company->id);

        $companyAdminNoStore = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $companyAdminNoStore->assignRole(Roles::COMPANY_ADMIN->value);
        $this->actingAs($companyAdminNoStore);
        session()->forget($companyAdminNoStore->posActiveStoreSessionKey());

        $component = Livewire::test(PosTerminal::class)->assertSet('storeId', null);

        // 1. requireStore: true + notifyOnError: false -> returns select_store_first WITHOUT toast
        $component
            ->call('scanBarcode', '6281009998881')
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.select_store_first'))
            ->assertNotNotified()
            ->call('lookupReturnableInvoice', 'SI-2026-00001')
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.select_store_first'))
            ->assertNotNotified()
            ->call('getRecentReturnableInvoices')
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.select_store_first'))
            ->assertNotNotified()
            ->call('openCashShift', ['opening_float' => 100])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.select_store_first'))
            ->assertNotNotified()
            ->call('recordCashMovement', ['type' => CashMovementType::CashIn->value, 'amount' => 10, 'reason' => 'Float'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.select_store_first'))
            ->assertNotNotified()
            ->call('closeCashShift', ['actual_cash' => 100])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.select_store_first'))
            ->assertNotNotified();

        // 2. requireStore: true + notifyOnError: true -> returns select_store_first AND sends danger toast
        foreach (['getHeldInvoices' => [null], 'fetchDraftInvoice' => [1], 'discardDraftInvoice' => [1]] as $method => $args) {
            session()->forget('filament.notifications');
            $component
                ->call($method, ...$args)
                ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.select_store_first'))
                ->assertNotified(
                    Notification::make()
                        ->danger()
                        ->title(__('pos.select_store_first'))
                );
        }

        // 3. requireStore: false on createCustomer succeeds even when storeId is null
        $component
            ->call('createCustomer', [
                'name' => '  HQ Walk-In Customer  ',
                'phone' => '01055566677',
            ])
            ->assertReturned(fn (array $res): bool => $res['success'] === true
                && ($res['data']['name'] ?? null) === 'HQ Walk-In Customer')
            ->assertNotified(__('pos.customer_created_successfully'));

        $this->assertDatabaseHas('customers', [
            'company_id' => $this->company->id,
            'name' => 'HQ Walk-In Customer',
        ]);

        // 4. requireStore: false on createShippingDestination enters validator & flags store_id field error
        $component
            ->call('createShippingDestination', [
                'name' => 'Cairo Zone',
                'cost' => 25,
            ])
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && isset($res['errors']['store_id'])
                && $res['message'] === __('pos.select_store_first'));
    }

    public function test_real_rpc_callers_verify_by_reference_context_notifications_and_silent_unexpected_failures(): void
    {
        Log::spy();
        Exceptions::fake();

        // 1. recordCashMovement before shift resolves: logs shift_id: null & sanitized movement_type without toast
        Livewire::test(PosTerminal::class)
            ->call('recordCashMovement', [
                'type' => CashMovementType::CashIn->value,
                'amount' => '25.00',
                'reason' => 'Initial float top-up',
            ])
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('cash_shift.cannot_modify_closed_shift'))
            ->assertNotNotified();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'POS Record Cash Movement Conflict'
                && array_key_exists('shift_id', $ctx)
                && $ctx['shift_id'] === null
                && ($ctx['movement_type'] ?? null) === CashMovementType::CashIn->value)
            ->once();

        // 2. closeCashShift before shift resolves: logs shift_id: null without toast
        Livewire::test(PosTerminal::class)
            ->call('closeCashShift', ['actual_cash' => '100.00'])
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('cash_shift.shift_already_closed'))
            ->assertNotNotified();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'POS Close Cash Shift Conflict'
                && array_key_exists('shift_id', $ctx)
                && $ctx['shift_id'] === null)
            ->once();

        // 3. recordCashMovement failing unexpectedly AFTER resolving open shift populates shift_id by reference
        $shift = CashShiftService::make()->openShift($this->store->id, $this->cashier->id, 150.00);
        $mockShift = Mockery::mock(CashShiftService::class)->makePartial();
        $mockShift->shouldReceive('getActiveShift')->andReturn($shift);
        $mockShift->shouldReceive('recordMovement')->andThrow(new RuntimeException('Secret ledger trigger failure'));
        $this->instance(CashShiftService::class, $mockShift);

        Livewire::test(PosTerminal::class)
            ->call('recordCashMovement', [
                'type' => CashMovementType::PettyCashOut->value,
                'amount' => '12.50',
                'reason' => 'Packaging supplies',
            ])
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('pos.unexpected_error'))
            ->assertNotNotified();

        $this->assertSame(0, CashMovement::query()->count());
        Exceptions::assertReported(RuntimeException::class);
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'POS Record Cash Movement Failed'
                && ($ctx['shift_id'] ?? null) === $shift->id
                && ($ctx['movement_type'] ?? null) === CashMovementType::PettyCashOut->value
                && ($ctx['error'] ?? null) === 'Secret ledger trigger failure')
            ->once();

        // 4. fetchDraftInvoice (notifyOnError: true) on conflict sends danger toast with failureTitle + domain body
        session()->forget('filament.notifications');
        $finalized = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        Livewire::test(PosTerminal::class)
            ->call('fetchDraftInvoice', $finalized->id)
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === DraftInvoiceUnavailableException::alreadySettled()->getMessage())
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('pos.draft_resume_failed'))
                    ->body(DraftInvoiceUnavailableException::alreadySettled()->getMessage())
            );

        // 5. Unexpected errors on notifyOnError: true RPCs emit danger notifications with pos.unexpected_error
        $mockCheckout = Mockery::mock(PosCheckoutService::class)->makePartial();
        $mockCheckout->shouldReceive('getHeldInvoices')->andThrow(new RuntimeException('Secret held crash'));
        $mockCheckout->shouldReceive('discardDraftInvoice')->andThrow(new RuntimeException('Secret discard crash'));
        $this->instance(PosCheckoutService::class, $mockCheckout);

        session()->forget('filament.notifications');
        Livewire::test(PosTerminal::class)
            ->call('getHeldInvoices', 'VIP')
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('pos.unexpected_error'))
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('pos.held_invoices_load_failed'))
                    ->body(__('pos.unexpected_error'))
            );

        Livewire::test(PosTerminal::class)
            ->call('discardDraftInvoice', $finalized->id)
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('pos.unexpected_error'))
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('pos.draft_discard_failed'))
                    ->body(__('pos.unexpected_error'))
            );

        // 6. getRecentReturnableInvoices (notifyOnError: false) masks unexpected DB error silently
        $recentComponent = Livewire::test(PosTerminal::class);

        try {
            SaleInvoice::addGlobalScope('simulate_recent_returnable_failure', static function (): void {
                throw new RuntimeException('Secret returnable list DB error');
            });

            $recentComponent
                ->call('getRecentReturnableInvoices')
                ->assertReturned(fn (array $res): bool => $res['success'] === false
                    && $res['message'] === __('pos.unexpected_error'))
                ->assertNotNotified();

            Log::shouldHaveReceived('error')
                ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'POS Load Recent Returnable Invoices Failed'
                    && ($ctx['error'] ?? null) === 'Secret returnable list DB error')
                ->once();
        } finally {
            $reflection = new ReflectionClass(SaleInvoice::class);
            $property = $reflection->getProperty('globalScopes');
            $scopes = $property->getValue();
            unset($scopes[SaleInvoice::class]['simulate_recent_returnable_failure']);
            $property->setValue(null, $scopes);
        }
    }
}
