<?php

namespace Tests\Feature;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\DTOs\Checkout\CartItemDTO;
use App\DTOs\Checkout\CheckoutMetaDataDTO;
use App\Enums\ExtraItemActionType;
use App\Enums\InvoiceType;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\Roles;
use App\Enums\SaleInvoiceStatus;
use App\Exceptions\DraftInvoiceUnavailableException;
use App\Filament\Pages\PosTerminal;
use App\Models\Company;
use App\Models\InvoiceExtraItemPreset;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Services\LocaleService;
use App\Services\PosCheckoutService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Notifications\Livewire\Notifications as FilamentNotificationsComponent;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PosTerminalCoverageGapsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $storeA;

    private Store $storeB;

    private User $companyAdmin;

    private ProductCategory $categoryA;

    private TaxClass $taxClass;

    private UnitOfMeasure $integerUom;

    private UnitOfMeasure $decimalUom;

    private ProductVariant $variantA;

    private ProductVariant $variantB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        $this->storeA = Store::factory()->create([
            'company_id' => $this->company->id,
            'is_active' => true,
            'pos_require_open_shift' => false,
            'back_office_require_open_shift' => false,
        ]);
        $this->storeB = Store::factory()->create([
            'company_id' => $this->company->id,
            'is_active' => true,
            'pos_require_open_shift' => false,
            'back_office_require_open_shift' => false,
        ]);

        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->company->id);

        $this->companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'is_active' => true,
        ]);
        $this->companyAdmin->assignRole(Roles::COMPANY_ADMIN->value);

        $this->taxClass = TaxClass::factory()->create(['company_id' => $this->company->id, 'rate' => 0]);

        $this->categoryA = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_en' => 'Coffee Beans',
            'name_ar' => 'حبوب القهوة',
            'is_active' => true,
        ]);

        $categoryB = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'is_active' => true,
        ]);

        $this->integerUom = UnitOfMeasure::factory()->integerOnly()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_en' => 'Box',
            'name_ar' => 'صندوق',
        ]);

        $this->decimalUom = UnitOfMeasure::factory()->allowingDecimals(3)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_en' => 'Kilogram',
            'name_ar' => 'كيلوجرام',
        ]);

        $productA = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'category_id' => $this->categoryA->id,
            'tax_class_id' => $this->taxClass->id,
            'name_en' => 'Colombian Roast',
            'name_ar' => 'تحميص كولومبي',
            'is_active' => true,
        ]);

        $this->variantA = ProductVariant::factory()->withStock(25)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $productA->id,
            'uom_id' => $this->integerUom->id,
            'name_en' => '250g',
            'name_ar' => '250 جم',
            'retail_price' => 40.00,
            'is_active' => true,
        ]);

        $productB = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'category_id' => $categoryB->id,
            'tax_class_id' => $this->taxClass->id,
            'is_active' => true,
        ]);

        $this->variantB = ProductVariant::factory()->withStock(15)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'product_id' => $productB->id,
            'uom_id' => $this->integerUom->id,
            'retail_price' => 60.00,
            'is_active' => true,
        ]);

        $this->actingAs($this->companyAdmin);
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
    public function test_page_metadata_and_computed_permission_truth_table(string $locale): void
    {
        App::setLocale($locale);

        // 1. Static / presentation metadata
        $this->assertSame(__('pos.terminal'), PosTerminal::getNavigationLabel());
        $this->assertSame(__('pos.register'), PosTerminal::getNavigationGroup());

        $adminComponent = Livewire::test(PosTerminal::class);
        $page = $adminComponent->instance();
        $this->assertSame(__('pos.terminal'), $page->getTitle());
        $this->assertSame('', $page->getHeading());
        $this->assertSame([], $page->getBreadcrumbs());

        // Full company admin has every computed capability enabled
        $this->assertTrue($page->canCheckout);
        $this->assertTrue($page->canHoldCart);
        $this->assertTrue($page->canDiscardDraft);
        $this->assertTrue($page->canCreateCustomer);
        $this->assertTrue($page->canCreateShippingDestination);
        $this->assertTrue($page->canPrintReceipt);
        $this->assertTrue($page->canManageOwnShift);
        $this->assertTrue($page->canViewShiftSummary);
        $this->assertTrue($page->canCreateSaleReturn);

        // 2. User with update_sale_invoice + finalize_sale_invoice (NO create_sale_invoice) still has canCheckout & canHoldCart
        $updater = $this->createUserWithPermissions(
            ['access_pos', 'update_sale_invoice', 'finalize_sale_invoice'],
            $this->storeA->id
        );
        $this->actingAs($updater);
        setPermissionsTeamId($this->company->id);

        $updaterPage = Livewire::test(PosTerminal::class)->instance();
        $this->assertTrue($updaterPage->canCheckout);
        $this->assertTrue($updaterPage->canHoldCart);
        $this->assertFalse($updaterPage->canDiscardDraft);
        $this->assertFalse($updaterPage->canCreateCustomer);
        $this->assertFalse($updaterPage->canCreateShippingDestination);
        $this->assertFalse($updaterPage->canPrintReceipt);
        $this->assertFalse($updaterPage->canManageOwnShift);
        $this->assertFalse($updaterPage->canViewShiftSummary);
        $this->assertFalse($updaterPage->canCreateSaleReturn);

        // 3. Individual granular permissions gated by access_pos vs standalone read permissions
        $allScopedPermsUser = $this->createUserWithPermissions([
            'access_pos',
            'create_shipping_destination',
            'manage_own_cash_shift',
            'create_sale_return',
            'view_cash_shift',
            'view_sale_invoice',
        ], $this->storeA->id);
        $this->actingAs($allScopedPermsUser);
        setPermissionsTeamId($this->company->id);

        $granularComponent = Livewire::test(PosTerminal::class);
        $granularPage = $granularComponent->instance();
        $this->assertFalse($granularPage->canCheckout);
        $this->assertFalse($granularPage->canHoldCart);
        $this->assertTrue($granularPage->canCreateShippingDestination);
        $this->assertTrue($granularPage->canManageOwnShift);
        $this->assertTrue($granularPage->canViewShiftSummary);
        $this->assertTrue($granularPage->canCreateSaleReturn);
        $this->assertTrue($granularPage->canPrintReceipt);

        // Revoke access_pos mid-session and clear #[Computed] memoization for a fresh read on the mounted component
        $allScopedPermsUser->revokePermissionTo('access_pos');
        $allScopedPermsUser->unsetRelation('permissions')->unsetRelation('roles');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        unset($granularPage->canCreateShippingDestination, $granularPage->canManageOwnShift, $granularPage->canCreateSaleReturn, $granularPage->canViewShiftSummary, $granularPage->canPrintReceipt);

        $this->assertFalse($granularPage->canCreateShippingDestination);
        $this->assertFalse($granularPage->canManageOwnShift);
        $this->assertFalse($granularPage->canCreateSaleReturn);
        $this->assertTrue($granularPage->canViewShiftSummary);
        $this->assertTrue($granularPage->canPrintReceipt);

        // 4. Missing access_pos even when create + finalize invoice permissions are granted
        $noPosAccess = $this->createUserWithPermissions([
            'create_sale_invoice',
            'finalize_sale_invoice',
            'delete_sale_invoice',
            'create_customer',
        ], $this->storeA->id);
        $this->actingAs($noPosAccess);
        setPermissionsTeamId($this->company->id);

        $this->assertFalse(PosTerminal::canAccess());
        Livewire::test(PosTerminal::class)->assertForbidden();
    }

    #[DataProvider('localeProvider')]
    public function test_hold_and_resume_draft_exhaustive_guards_partial_success_and_unexpected_errors(string $locale): void
    {
        App::setLocale($locale);

        // Create held drafts in Store A and Store B
        $cartA = [[
            'variant_id' => $this->variantA->id,
            'qty' => 2,
            'price_type' => PriceType::Retail->value,
        ]];
        $existingDraftA = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray($cartA[0])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->storeA->id,
                'company_id' => $this->company->id,
                'payment_method' => PaymentMethod::Cash->value,
                'hold_reference' => 'Existing Draft A',
            ])
        );
        $targetDraftA = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray($cartA[0])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->storeA->id,
                'company_id' => $this->company->id,
                'payment_method' => PaymentMethod::Cash->value,
                'hold_reference' => 'Target Draft A',
            ])
        );
        $storeBCreator = $this->createUserWithPermissions(['access_pos', 'create_sale_invoice'], $this->storeB->id);
        $this->actingAs($storeBCreator);
        setPermissionsTeamId($this->company->id);
        $targetDraftB = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray([
                'variant_id' => $this->variantB->id,
                'qty' => 1,
                'price_type' => PriceType::Retail->value,
            ])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->storeB->id,
                'company_id' => $this->company->id,
                'payment_method' => PaymentMethod::Cash->value,
                'hold_reference' => 'Target Draft B',
            ])
        );

        // 1. User with create_sale_invoice (NO update_sale_invoice) cannot holdAndResumeDraft with draft_invoice_id set
        $createOnlyUser = $this->createUserWithPermissions(['access_pos', 'create_sale_invoice'], $this->storeA->id);
        $this->actingAs($createOnlyUser);
        setPermissionsTeamId($this->company->id);

        $createOnlyComponent = Livewire::test(PosTerminal::class);
        $unauthUpdate = $createOnlyComponent->instance()->holdAndResumeDraft(
            $cartA,
            ['payment_method' => PaymentMethod::Cash->value, 'draft_invoice_id' => $existingDraftA->id],
            $targetDraftA->id
        );
        $this->assertFalse($unauthUpdate['success']);
        $this->assertSame(__('pos.unauthorized_action'), $unauthUpdate['message']);
        $this->assertNull($unauthUpdate['data']);
        $createOnlyComponent->assertNotified(
            Notification::make()
                ->danger()
                ->title(__('pos.cart_hold_failed'))
                ->body(__('pos.unauthorized_action'))
        );

        // 2. Revoking access_pos mid-session blocks holdAndResumeDraft even when create_sale_invoice is held
        $createOnlyUser->revokePermissionTo('access_pos');
        $createOnlyUser->unsetRelation('permissions')->unsetRelation('roles');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $revokedRes = $createOnlyComponent->instance()->holdAndResumeDraft(
            $cartA,
            ['payment_method' => PaymentMethod::Cash->value],
            $targetDraftA->id
        );
        $this->assertFalse($revokedRes['success']);
        $this->assertSame(__('pos.unauthorized_action'), $revokedRes['message']);
        $createOnlyComponent->assertNotified(
            Notification::make()
                ->danger()
                ->title(__('pos.cart_hold_failed'))
                ->body(__('pos.unauthorized_action'))
        );

        // 3. Company-level admin with storeId === null fails hasActiveStore() guard cleanly
        $companyAdminRole = Role::where('company_id', $this->company->id)
            ->where('name', Roles::COMPANY_ADMIN->value)
            ->firstOrFail();
        $unselectedAdmin = $this->createUserWithPermissions([], null);
        $unselectedAdmin->assignRole($companyAdminRole);
        $this->actingAs($unselectedAdmin);
        setPermissionsTeamId($this->company->id);

        $noStoreComponent = Livewire::test(PosTerminal::class)->assertSet('storeId', null);
        $noStoreRes = $noStoreComponent->instance()->holdAndResumeDraft(
            $cartA,
            ['payment_method' => PaymentMethod::Cash->value],
            $targetDraftA->id
        );
        $this->assertFalse($noStoreRes['success']);
        $this->assertSame(__('pos.select_store_first'), $noStoreRes['message']);
        $this->assertNull($noStoreRes['data']);
        $noStoreComponent->assertNotified(
            Notification::make()
                ->danger()
                ->title(__('pos.select_store_first'))
        );

        // 4. User with update_sale_invoice (NO create_sale_invoice) CAN holdAndResumeDraft when draft_invoice_id IS set
        $updateOnlyUser = $this->createUserWithPermissions(['access_pos', 'update_sale_invoice'], $this->storeA->id);
        $this->actingAs($updateOnlyUser);
        setPermissionsTeamId($this->company->id);

        $updateComponent = Livewire::test(PosTerminal::class);
        $updateSwapRes = $updateComponent->instance()->holdAndResumeDraft(
            [[
                'variant_id' => $this->variantA->id,
                'qty' => 4,
                'price_type' => PriceType::Retail->value,
            ]],
            [
                'payment_method' => PaymentMethod::Cash->value,
                'draft_invoice_id' => $existingDraftA->id,
                'hold_reference' => 'Updated Via Swap',
            ],
            $targetDraftA->id
        );
        $this->assertTrue($updateSwapRes['success']);
        $this->assertSame($existingDraftA->id, $updateSwapRes['data']['held_invoice_id']);
        $this->assertSame($targetDraftA->id, $updateSwapRes['data']['resumed_draft']['id']);
        $this->assertSame('Updated Via Swap', $existingDraftA->fresh()->hold_reference);
        $this->assertSame(4.0, (float) $existingDraftA->items()->first()->quantity);
        $updateComponent->assertNotified(
            Notification::make()
                ->success()
                ->title(__('pos.cart_held_success'))
                ->body(__('pos.draft_invoice_created', ['number' => $existingDraftA->invoice_number]))
        );

        // 5. Step 1 ValidationException (integer-only UOM decimal qty) sends danger toast & keeps held count unchanged
        $this->actingAs($this->companyAdmin);
        setPermissionsTeamId($this->company->id);
        $adminComponent = Livewire::test(PosTerminal::class);
        $beforeCount = SaleInvoice::query()->filterByStore($this->storeA->id)->draft()->count();

        $valRes = $adminComponent->instance()->holdAndResumeDraft(
            [['variant_id' => $this->variantA->id, 'qty' => 1.5, 'price_type' => PriceType::Retail->value]],
            ['payment_method' => PaymentMethod::Cash->value],
            $targetDraftA->id
        );
        $this->assertFalse($valRes['success']);
        $this->assertNull($valRes['data']);
        $this->assertSame(
            __('pos.uom_decimals_not_allowed', [
                'product' => $this->variantA->full_qualified_name,
                'uom' => $this->integerUom->name,
            ]),
            $valRes['message']
        );
        $adminComponent->assertNotified(
            Notification::make()
                ->danger()
                ->title(__('pos.cart_hold_failed'))
                ->body($valRes['message'])
        );
        $this->assertSame($beforeCount, SaleInvoice::query()->filterByStore($this->storeA->id)->draft()->count());

        // 5b. Step 1 BusinessLogicException (trying to hold an already-finalized draft_invoice_id) logs warning, sends danger toast, skips Step 2
        $finalizedDraft = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'created_by' => $this->companyAdmin->id,
            'finalized_by' => $this->companyAdmin->id,
        ]);

        Log::spy();
        Exceptions::fake();

        $step1BusinessRes = $adminComponent->instance()->holdAndResumeDraft(
            $cartA,
            ['payment_method' => PaymentMethod::Cash->value, 'draft_invoice_id' => $finalizedDraft->id],
            $targetDraftA->id
        );
        $this->assertFalse($step1BusinessRes['success']);
        $this->assertNull($step1BusinessRes['data']);
        $this->assertSame(
            __('pos.draft_already_settled_hint', ['key' => PosTerminal::SHORTCUTS['clear_cart']]),
            $step1BusinessRes['message']
        );
        $adminComponent->assertNotified(
            Notification::make()
                ->danger()
                ->title(__('pos.draft_already_settled'))
                ->body(__('pos.draft_already_settled_hint', ['key' => PosTerminal::SHORTCUTS['clear_cart']]))
        );
        Exceptions::assertNotReported(DraftInvoiceUnavailableException::class);
        Log::shouldHaveReceived('warning')
            ->withArgs(function (string $message, array $ctx) use ($finalizedDraft, $targetDraftA): bool {
                return $message === 'POS Hold and Resume Hold Step Rejected'
                    && ($ctx['draft_invoice_id'] ?? null) === $finalizedDraft->id
                    && ($ctx['resume_draft_id'] ?? null) === $targetDraftA->id
                    && ($ctx['exception'] ?? null) === DraftInvoiceUnavailableException::class;
            });

        // 6. Step 2 BusinessLogicException (target belongs to Store B) commits Step 1, warns cashier, and logs Step 2 warning
        $crossStoreStep2 = $adminComponent->instance()->holdAndResumeDraft(
            $cartA,
            ['payment_method' => PaymentMethod::Cash->value, 'hold_reference' => 'Committed Before Step2 Fail'],
            $targetDraftB->id
        );
        $this->assertFalse($crossStoreStep2['success']);
        $this->assertIsInt($crossStoreStep2['data']['held_invoice_id']);
        $this->assertNull($crossStoreStep2['data']['resumed_draft']);
        $this->assertDatabaseHas('sale_invoices', [
            'id' => $crossStoreStep2['data']['held_invoice_id'],
            'hold_reference' => 'Committed Before Step2 Fail',
            'status' => SaleInvoiceStatus::Draft->value,
        ]);
        $this->assertSame($beforeCount + 1, $adminComponent->get('heldCartsCount'));

        $expectedStep1 = SaleInvoice::findOrFail($crossStoreStep2['data']['held_invoice_id']);
        $step2BusinessNotifications = new FilamentNotificationsComponent;
        $step2BusinessNotifications->mount();
        $mountedBusiness = $step2BusinessNotifications->notifications->values();
        $this->assertCount(2, $mountedBusiness);
        $this->assertSame(
            collect(Notification::make()->success()->title(__('pos.cart_held_success'))->body(__('pos.draft_invoice_created', ['number' => $expectedStep1->invoice_number]))->toArray())->except(['id'])->toArray(),
            collect($mountedBusiness[0]->toArray())->except(['id'])->toArray()
        );
        $this->assertSame(
            collect(Notification::make()->warning()->title(__('pos.draft_not_found'))->body(__('pos.draft_not_found_hint'))->toArray())->except(['id'])->toArray(),
            collect($mountedBusiness[1]->toArray())->except(['id'])->toArray()
        );

        Exceptions::assertNotReported(DraftInvoiceUnavailableException::class);
        Log::shouldHaveReceived('warning')->twice();
        Log::shouldHaveReceived('warning')
            ->withArgs(function (string $message, array $ctx) use ($crossStoreStep2, $targetDraftB): bool {
                return $message === 'POS Hold and Resume Target Unavailable'
                    && ($ctx['held_invoice_id'] ?? null) === $crossStoreStep2['data']['held_invoice_id']
                    && ($ctx['resume_draft_id'] ?? null) === $targetDraftB->id
                    && ($ctx['exception'] ?? null) === DraftInvoiceUnavailableException::class;
            });

        // 7. Step 2 unexpected RuntimeException commits Step 1, sends bilingual warning toast, logs error, and reports
        $mock = Mockery::mock(PosCheckoutService::class)->makePartial();
        $mock->shouldReceive('getDraftInvoiceForRehydration')
            ->once()
            ->andThrow(new RuntimeException('Unexpected Redis/DB timeout on Step 2'));
        $this->instance(PosCheckoutService::class, $mock);

        $unexpectedStep2 = $adminComponent->instance()->holdAndResumeDraft(
            $cartA,
            ['payment_method' => PaymentMethod::Cash->value, 'hold_reference' => 'Committed Before Crash'],
            $targetDraftA->id
        );
        $this->assertFalse($unexpectedStep2['success']);
        $this->assertSame(__('pos.unexpected_error'), $unexpectedStep2['message']);
        $this->assertIsInt($unexpectedStep2['data']['held_invoice_id']);
        $this->assertNull($unexpectedStep2['data']['resumed_draft']);

        $expectedUnexpectedStep1 = SaleInvoice::findOrFail($unexpectedStep2['data']['held_invoice_id']);
        $step2UnexpectedNotifications = new FilamentNotificationsComponent;
        $step2UnexpectedNotifications->mount();
        $mountedUnexpected = $step2UnexpectedNotifications->notifications->values();
        $this->assertCount(2, $mountedUnexpected);
        $this->assertSame(
            collect(Notification::make()->success()->title(__('pos.cart_held_success'))->body(__('pos.draft_invoice_created', ['number' => $expectedUnexpectedStep1->invoice_number]))->toArray())->except(['id'])->toArray(),
            collect($mountedUnexpected[0]->toArray())->except(['id'])->toArray()
        );
        $this->assertSame(
            collect(Notification::make()->warning()->title(__('pos.draft_resume_failed'))->body(__('pos.unexpected_error'))->toArray())->except(['id'])->toArray(),
            collect($mountedUnexpected[1]->toArray())->except(['id'])->toArray()
        );
        Exceptions::assertReported(RuntimeException::class);
        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(function (string $message, array $ctx) use ($unexpectedStep2, $targetDraftA): bool {
                return $message === 'POS Hold and Resume Target Failed'
                    && ($ctx['held_invoice_id'] ?? null) === $unexpectedStep2['data']['held_invoice_id']
                    && ($ctx['resume_draft_id'] ?? null) === $targetDraftA->id
                    && ($ctx['error'] ?? null) === 'Unexpected Redis/DB timeout on Step 2';
            });
    }

    public function test_switch_locale_aborts_when_pos_access_is_revoked_and_switches_when_authorized(): void
    {
        app(LocaleService::class)->setCurrentLocale('en');

        $user = $this->createUserWithPermissions(['access_pos'], $this->storeA->id);
        $this->actingAs($user);
        setPermissionsTeamId($this->company->id);

        $component = Livewire::test(PosTerminal::class);

        // Revoke access_pos mid-session: switchLocale must do nothing and must not redirect
        $user->revokePermissionTo('access_pos');
        $user->unsetRelation('permissions')->unsetRelation('roles');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $component->call('switchLocale', 'ar')
            ->assertNoRedirect();
        $this->assertSame('en', LocaleService::getCurrentLocale());

        // Restore access_pos: switches to 'ar' and redirects cleanly
        $user->givePermissionTo('access_pos');
        $user->unsetRelation('permissions')->unsetRelation('roles');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $component->call('switchLocale', 'ar')
            ->assertRedirect(PosTerminal::getUrl());
        $this->assertSame('ar', LocaleService::getCurrentLocale());
    }

    #[DataProvider('localeProvider')]
    public function test_get_extra_item_presets_enforces_access_store_active_and_invoice_type_filters(string $locale): void
    {
        App::setLocale($locale);

        $validSalePreset = InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name' => 'Gift Wrapping',
            'action_type' => ExtraItemActionType::Addition,
            'amount' => 15.50,
            'invoice_type' => InvoiceType::SaleInvoice,
            'notes' => 'Ribbon included',
            'is_active' => true,
        ]);

        // Must be excluded: inactive sale preset, purchase preset, sale return preset, other store preset
        InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name' => 'Inactive Fee',
            'invoice_type' => InvoiceType::SaleInvoice,
            'is_active' => false,
        ]);
        InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name' => 'Return Restocking Fee',
            'invoice_type' => InvoiceType::SaleReturn,
            'is_active' => true,
        ]);
        InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name' => 'Purchase Freight',
            'invoice_type' => InvoiceType::PurchaseInvoice,
            'is_active' => true,
        ]);
        InvoiceExtraItemPreset::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'name' => 'Store B Bag',
            'invoice_type' => InvoiceType::SaleInvoice,
            'is_active' => true,
        ]);

        // 1. Company admin without store selected returns []
        $companyAdminRole = Role::where('company_id', $this->company->id)
            ->where('name', Roles::COMPANY_ADMIN->value)
            ->firstOrFail();
        $unselectedAdmin = $this->createUserWithPermissions([], null);
        $unselectedAdmin->assignRole($companyAdminRole);
        $this->actingAs($unselectedAdmin);
        setPermissionsTeamId($this->company->id);

        $noStoreComponent = Livewire::test(PosTerminal::class)->assertSet('storeId', null);
        $this->assertSame([], $noStoreComponent->instance()->getExtraItemPresets());

        // 2. Authorized store user receives strictly the active SaleInvoice presets for their store
        $cashier = $this->createUserWithPermissions(['access_pos'], $this->storeA->id);
        $this->actingAs($cashier);
        setPermissionsTeamId($this->company->id);

        $component = Livewire::test(PosTerminal::class);
        $presets = $component->instance()->getExtraItemPresets();

        $this->assertCount(1, $presets);
        $this->assertSame($validSalePreset->id, $presets[0]['id']);
        $this->assertSame('Gift Wrapping', $presets[0]['name']);
        $this->assertSame(ExtraItemActionType::Addition->value, $presets[0]['action_type']);
        $this->assertSame('15.50', (string) $presets[0]['amount']);
        $this->assertSame('Ribbon included', $presets[0]['notes']);

        // 3. Revoking access_pos mid-session returns [] silently
        $cashier->revokePermissionTo('access_pos');
        $cashier->unsetRelation('permissions')->unsetRelation('roles');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertSame([], $component->instance()->getExtraItemPresets());

        // 4. Unexpected query exception returns [] and sends bilingual danger toast
        $cashier->givePermissionTo('access_pos');
        $cashier->unsetRelation('permissions')->unsetRelation('roles');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Log::spy();
        Exceptions::fake();

        InvoiceExtraItemPreset::addGlobalScope('simulate_preset_failure', function (Builder $builder): void {
            throw new RuntimeException('Preset query timeout');
        });

        try {
            $fallback = $component->instance()->getExtraItemPresets();
            $this->assertSame([], $fallback);
        } finally {
            $ref = new ReflectionProperty(Model::class, 'globalScopes');
            $scopes = $ref->getValue();
            unset($scopes[InvoiceExtraItemPreset::class]['simulate_preset_failure']);
            $ref->setValue(null, $scopes);
        }

        Exceptions::assertReported(RuntimeException::class);
        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(fn (string $message): bool => $message === 'POS Get Extra Item Presets Failed');
    }

    public function test_get_localized_cart_labels_returns_uom_decimal_flags_active_status_and_blocks_unauthorized(): void
    {
        $productDecimal = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'category_id' => $this->categoryA->id,
            'tax_class_id' => $this->taxClass->id,
            'name_en' => 'Bulk Sugar',
            'name_ar' => 'سكر سائب',
            'is_active' => true,
        ]);
        $decimalVariant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $productDecimal->id,
            'uom_id' => $this->decimalUom->id,
            'name_en' => 'Loose',
            'name_ar' => 'فرط',
            'is_active' => true,
        ]);

        $inactiveVariant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $productDecimal->id,
            'uom_id' => $this->integerUom->id,
            'is_active' => false,
        ]);

        $inactiveParentProduct = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'category_id' => $this->categoryA->id,
            'tax_class_id' => $this->taxClass->id,
            'is_active' => false,
        ]);
        $variantUnderInactiveParent = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $inactiveParentProduct->id,
            'uom_id' => $this->decimalUom->id,
            'is_active' => true,
        ]);

        $user = $this->createUserWithPermissions(['access_pos'], $this->storeA->id);
        $this->actingAs($user);
        setPermissionsTeamId($this->company->id);
        app(LocaleService::class)->setCurrentLocale('en');

        $component = Livewire::test(PosTerminal::class);
        $res = $component->instance()->getLocalizedCartLabels([
            $this->variantA->id,
            $decimalVariant->id,
            $decimalVariant->id, // duplicate
            $inactiveVariant->id,
            $variantUnderInactiveParent->id,
            $this->variantB->id, // Store B - must be excluded
            0,
            -9,
        ]);

        $this->assertTrue($res['success']);
        $variants = $res['data']['variants'];
        $this->assertCount(4, $variants);
        $this->assertArrayNotHasKey($this->variantB->id, $variants);

        // Integer-only UOM, active
        $this->assertSame([
            'name' => 'Colombian Roast - 250g',
            'uom_name' => 'Box',
            'allow_decimals' => false,
            'allowed_decimals' => 0,
            'is_active' => true,
        ], $variants[$this->variantA->id]);

        // Decimal UOM, active
        $this->assertSame([
            'name' => 'Bulk Sugar - Loose',
            'uom_name' => 'Kilogram',
            'allow_decimals' => true,
            'allowed_decimals' => 3,
            'is_active' => true,
        ], $variants[$decimalVariant->id]);

        // Deactivated variant and deactivated parent product both report is_active: false
        $this->assertFalse($variants[$inactiveVariant->id]['is_active']);
        $this->assertFalse($variants[$variantUnderInactiveParent->id]['is_active']);

        // Revoking access_pos mid-session blocks getLocalizedCartLabels cleanly
        $user->revokePermissionTo('access_pos');
        $user->unsetRelation('permissions')->unsetRelation('roles');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $unauth = $component->instance()->getLocalizedCartLabels([$this->variantA->id]);
        $this->assertFalse($unauth['success']);
        $this->assertSame(__('pos.unauthorized_action'), $unauth['message']);
    }

    public function test_paginated_variants_updating_hooks_and_inactive_search_visibility(): void
    {
        $otherCategory = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'name_en' => 'Accessories',
            'is_active' => true,
        ]);

        $activeProduct = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'category_id' => $otherCategory->id,
            'tax_class_id' => $this->taxClass->id,
            'name_en' => 'Catalog Item',
            'is_active' => true,
        ]);

        // Seed 12 active variants so default perPage=10 spans 2 pages
        for ($i = 1; $i <= 12; $i++) {
            ProductVariant::factory()->withStock(5)->create([
                'company_id' => $this->company->id,
                'store_id' => $this->storeA->id,
                'product_id' => $activeProduct->id,
                'uom_id' => $this->integerUom->id,
                'name_en' => "Variant {$i}",
                'is_active' => true,
            ]);
        }

        // Inactive variant under active product AND active variant under inactive parent product
        $inactiveVariant = ProductVariant::factory()->withStock(5)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $activeProduct->id,
            'uom_id' => $this->integerUom->id,
            'name_en' => 'HiddenGhostVariant',
            'is_active' => false,
        ]);

        $inactiveParent = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'category_id' => $otherCategory->id,
            'tax_class_id' => $this->taxClass->id,
            'name_en' => 'ArchivedParentBrand',
            'is_active' => false,
        ]);
        $variantUnderArchivedParent = ProductVariant::factory()->withStock(5)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $inactiveParent->id,
            'uom_id' => $this->integerUom->id,
            'name_en' => 'ArchivedChild',
            'is_active' => true,
        ]);

        // 1. Admin without selected store gets empty paginator
        $companyAdminRole = Role::where('company_id', $this->company->id)
            ->where('name', Roles::COMPANY_ADMIN->value)
            ->firstOrFail();
        $unselectedAdmin = $this->createUserWithPermissions([], null);
        $unselectedAdmin->assignRole($companyAdminRole);
        $this->actingAs($unselectedAdmin);
        setPermissionsTeamId($this->company->id);

        $emptyComponent = Livewire::test(PosTerminal::class)->assertSet('storeId', null);
        $this->assertSame(0, $emptyComponent->viewData('products')->total());

        // 2. Store user browsing default catalog sees only the 13 active variants (variantA + 12 seeded), hiding both inactive items
        $this->actingAs($this->companyAdmin);
        setPermissionsTeamId($this->company->id);

        $component = Livewire::test(PosTerminal::class);
        $products = $component->viewData('products');
        $this->assertSame(13, $products->total());

        // Navigate to page 2, then filter by categoryId -> updatingCategoryId resets to page 1
        $component->call('setPage', 2);
        $this->assertSame(2, $component->viewData('products')->currentPage());

        $component->set('categoryId', $this->categoryA->id);
        $filtered = $component->viewData('products');
        $this->assertSame(1, $filtered->currentPage());
        $this->assertSame(1, $filtered->total());
        $this->assertSame($this->variantA->id, $filtered->items()[0]['id']);

        // Clear category, navigate to page 2, then search for inactive items -> updatingSearch resets to page 1 and surfaces inactive items
        $component->set('categoryId', null)->call('setPage', 2);
        $this->assertSame(2, $component->viewData('products')->currentPage());

        $component->set('search', 'HiddenGhostVariant');
        $ghostResults = $component->viewData('products');
        $this->assertSame(1, $ghostResults->currentPage());
        $this->assertSame(1, $ghostResults->total());
        $this->assertSame($inactiveVariant->id, $ghostResults->items()[0]['id']);
        $this->assertFalse($ghostResults->items()[0]['is_active']);

        $component->set('search', 'ArchivedParentBrand');
        $archivedResults = $component->viewData('products');
        $this->assertSame(1, $archivedResults->total());
        $this->assertSame($variantUnderArchivedParent->id, $archivedResults->items()[0]['id']);
        $this->assertFalse($archivedResults->items()[0]['is_active']);
    }

    public function test_validate_checkout_payload_covers_cross_store_shipping_cross_company_draft_and_indexed_uom_errors(): void
    {
        $company2 = Company::factory()->create(['is_active' => true]);
        $store2 = Store::factory()->create(['company_id' => $company2->id, 'is_active' => true]);
        $foreignDraft = SaleInvoice::factory()->create([
            'company_id' => $company2->id,
            'store_id' => $store2->id,
            'created_by' => $this->companyAdmin->id,
        ]);

        $destStoreB = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'name' => 'Store B Only',
            'cost' => 20.00,
        ]);

        $decimalVariant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $this->variantA->product_id,
            'uom_id' => $this->decimalUom->id,
            'retail_price' => 30.00,
            'is_active' => true,
        ]);

        $component = Livewire::test(PosTerminal::class);
        $method = new ReflectionMethod(PosTerminal::class, 'validateCheckoutPayload');

        // 1. Shipping destination belonging to Store B fails validation for Store A
        try {
            $method->invoke(
                $component->instance(),
                [['variant_id' => $this->variantA->id, 'qty' => 1, 'price_type' => PriceType::Retail->value]],
                [
                    'store_id' => $this->storeA->id,
                    'company_id' => $this->company->id,
                    'payment_method' => PaymentMethod::Cash->value,
                    'shipping_destination_id' => $destStoreB->id,
                ]
            );
            $this->fail('Expected ValidationException for cross-store shipping_destination_id.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('meta.shipping_destination_id', $e->errors());
        }

        // 2. Draft belonging to another company fails with localized draft_not_found message
        try {
            $method->invoke(
                $component->instance(),
                [['variant_id' => $this->variantA->id, 'qty' => 1, 'price_type' => PriceType::Retail->value]],
                [
                    'store_id' => $this->storeA->id,
                    'company_id' => $this->company->id,
                    'payment_method' => PaymentMethod::Cash->value,
                    'draft_invoice_id' => $foreignDraft->id,
                ]
            );
            $this->fail('Expected ValidationException for cross-company draft_invoice_id.');
        } catch (ValidationException $e) {
            $this->assertSame(__('pos.draft_not_found'), $e->errors()['meta.draft_invoice_id'][0]);
        }

        // 3. Negative shipping_cost and invalid extra_items action_type fail cleanly
        try {
            $method->invoke(
                $component->instance(),
                [['variant_id' => $this->variantA->id, 'qty' => 1, 'price_type' => PriceType::Retail->value]],
                [
                    'store_id' => $this->storeA->id,
                    'company_id' => $this->company->id,
                    'payment_method' => PaymentMethod::Cash->value,
                    'shipping_cost' => -5,
                    'extra_items' => [
                        ['name' => 'Fee', 'amount' => 10, 'action_type' => 'invalid_action'],
                    ],
                ]
            );
            $this->fail('Expected ValidationException for negative shipping_cost and invalid action_type.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('meta.shipping_cost', $e->errors());
            $this->assertArrayHasKey('meta.extra_items.0.action_type', $e->errors());
        }

        // 4. UOM validation error on index #1 targets cart.1.qty specifically
        try {
            $method->invoke(
                $component->instance(),
                [
                    ['variant_id' => $decimalVariant->id, 'qty' => 1.255, 'price_type' => PriceType::Retail->value], // valid 3 decimals
                    ['variant_id' => $this->variantA->id, 'qty' => 2.5, 'price_type' => PriceType::Retail->value], // invalid for integer-only Box
                ],
                [
                    'store_id' => $this->storeA->id,
                    'company_id' => $this->company->id,
                    'payment_method' => PaymentMethod::Cash->value,
                ]
            );
            $this->fail('Expected ValidationException on cart.1.qty.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cart.1.qty', $e->errors());
            $this->assertArrayNotHasKey('cart.0.qty', $e->errors());
        }
    }

    public function test_server_owned_pos_properties_are_locked_and_unused_php_is_processing_removed(): void
    {
        $this->assertFalse(property_exists(PosTerminal::class, 'isProcessing'));

        $component = Livewire::test(PosTerminal::class);

        // Client-owned catalog filters must stay writable
        $component->set('search', 'Roast')
            ->set('categoryId', $this->categoryA->id)
            ->assertSet('search', 'Roast')
            ->assertSet('categoryId', $this->categoryA->id);

        // Alpine local isProcessing bindings in Blade remain intact without the unused PHP Livewire property
        $component->assertSeeHtml('isProcessing: false')
            ->assertSeeHtml(':disabled="isProcessing"');

        $lockedPayloads = [
            ['storeId', $this->storeB->id],
            ['storeName', 'Tampered Branch'],
            ['currencySymbol', 'EUR'],
            ['storeList', []],
            ['categoryList', []],
            ['customerList', []],
            ['shippingDestinationList', []],
            ['paymentMethodList', []],
            ['perPage', 100000],
            ['heldCartsCount', 999],
            ['requireOpenShift', false],
            ['backOfficeRequireOpenShift', true],
            ['activeShift', ['id' => 999]],
            ['activeShiftMovements', [['id' => 1, 'amount' => 50]]],
        ];

        foreach ($lockedPayloads as [$property, $payload]) {
            try {
                Livewire::test(PosTerminal::class)->set($property, $payload);
                $this->fail("Expected CannotUpdateLockedPropertyException when mutating locked property [{$property}].");
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
