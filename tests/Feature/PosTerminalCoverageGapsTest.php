<?php

namespace Tests\Feature;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\DTOs\Checkout\CartItemDTO;
use App\DTOs\Checkout\CheckoutMetaDataDTO;
use App\DTOs\Pos\PosProductVariantDTO;
use App\Enums\DiscountType;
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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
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
            ]),
            $this->companyAdmin->id
        );
        $targetDraftA = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray($cartA[0])],
            CheckoutMetaDataDTO::fromArray([
                'store_id' => $this->storeA->id,
                'company_id' => $this->company->id,
                'payment_method' => PaymentMethod::Cash->value,
                'hold_reference' => 'Target Draft A',
            ]),
            $this->companyAdmin->id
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
            ]),
            $storeBCreator->id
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
                ->body(__('pos.draft_invoice_updated', ['number' => $existingDraftA->invoice_number]))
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
        config()->set('app.bilingual_enabled', true);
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
        config()->set('app.bilingual_enabled', true);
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
        auth()->logout();
        $company2 = Company::factory()->create(['is_active' => true]);
        $store2 = Store::factory()->create(['company_id' => $company2->id, 'is_active' => true]);
        $foreignDraft = SaleInvoice::factory()->create([
            'company_id' => $company2->id,
            'store_id' => $store2->id,
            'created_by' => $this->companyAdmin->id,
        ]);
        $this->actingAs($this->companyAdmin);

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

    public function test_save_draft_invoice_orders_variant_locks_by_id_and_skips_for_update_on_hold(): void
    {
        $secondVariant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $this->variantA->product_id,
            'uom_id' => $this->integerUom->id,
            'retail_price' => 30.00,
            'is_active' => true,
        ]);

        // Pass variant IDs in descending order intentionally to verify ORDER BY id asc
        $cart = [
            CartItemDTO::fromArray(['variant_id' => $secondVariant->id, 'qty' => 1, 'price_type' => PriceType::Retail->value]),
            CartItemDTO::fromArray(['variant_id' => $this->variantA->id, 'qty' => 1, 'price_type' => PriceType::Retail->value]),
        ];
        $meta = CheckoutMetaDataDTO::fromArray([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'payment_method' => PaymentMethod::Cash->value,
        ]);

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            if (str_contains($query->sql, 'product_variants')) {
                $queries[] = strtolower($query->sql);
            }
        });

        // 1. holdCart() orders by id ascending and does NOT lock variants with FOR UPDATE
        PosCheckoutService::make()->holdCart($cart, $meta, $this->companyAdmin->id);

        $holdVariantQuery = collect($queries)->first(
            static fn (string $sql): bool => str_contains($sql, 'order by') && ! str_contains($sql, 'update `product_variants`')
        );
        $this->assertNotNull($holdVariantQuery);
        $this->assertStringNotContainsString('for update', $holdVariantQuery);

        // 2. checkout() orders by id ascending AND locks variants with FOR UPDATE
        $queries = [];
        PosCheckoutService::make()->checkout($cart, $meta, $this->companyAdmin->id);

        $checkoutVariantQuery = collect($queries)->first(
            static fn (string $sql): bool => str_contains($sql, 'order by') && str_contains($sql, 'for update')
        );
        $this->assertNotNull($checkoutVariantQuery);
    }

    #[DataProvider('localeProvider')]
    public function test_discard_draft_invoice_throws_localized_domain_exceptions_for_missing_cross_store_and_settled_drafts(string $locale): void
    {
        App::setLocale($locale);

        $storeBDraft = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'created_by' => $this->companyAdmin->id,
        ]);

        $finalizedDraft = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'created_by' => $this->companyAdmin->id,
            'finalized_by' => $this->companyAdmin->id,
        ]);

        $service = PosCheckoutService::make();

        // 1. Non-existent draft -> DraftInvoiceUnavailableException::notFound() (non-conflict)
        try {
            $service->discardDraftInvoice(999999, $this->storeA->id);
            $this->fail('Expected DraftInvoiceUnavailableException::notFound() for missing draft.');
        } catch (DraftInvoiceUnavailableException $e) {
            $this->assertFalse($e->isConflict());
            $this->assertSame(__('pos.draft_not_found'), $e->getTitle());
            $this->assertSame(__('pos.draft_not_found_hint'), $e->getMessage());
        }

        // 2. Cross-store draft -> DraftInvoiceUnavailableException::notFound() and Store B draft remains intact
        try {
            $service->discardDraftInvoice($storeBDraft->id, $this->storeA->id);
            $this->fail('Expected DraftInvoiceUnavailableException::notFound() for cross-store draft.');
        } catch (DraftInvoiceUnavailableException $e) {
            $this->assertFalse($e->isConflict());
            $this->assertSame(__('pos.draft_not_found_hint'), $e->getMessage());
        }
        $this->assertDatabaseHas('sale_invoices', ['id' => $storeBDraft->id]);

        // 3. Already finalized draft -> DraftInvoiceUnavailableException::alreadySettled() (conflict)
        try {
            $service->discardDraftInvoice($finalizedDraft->id, $this->storeA->id);
            $this->fail('Expected DraftInvoiceUnavailableException::alreadySettled() for finalized draft.');
        } catch (DraftInvoiceUnavailableException $e) {
            $this->assertTrue($e->isConflict());
            $this->assertSame(__('pos.draft_already_settled_hint', ['key' => PosTerminal::SHORTCUTS['clear_cart']]), $e->getMessage());
        }

        // 4. Livewire PosTerminal RPC handles missing draft cleanly without Log::error or report()
        Log::spy();
        Exceptions::fake();

        Livewire::test(PosTerminal::class)
            ->call('discardDraftInvoice', 999999)
            ->assertReturned(fn (array $res): bool => $res['success'] === false
                && $res['message'] === __('pos.draft_not_found_hint'))
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('pos.draft_discard_failed'))
                    ->body(__('pos.draft_not_found_hint'))
            );

        Exceptions::assertNothingReported();
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
    }

    #[DataProvider('localeProvider')]
    public function test_draft_rehydration_warns_cashier_when_draft_items_are_missing_in_english_and_arabic(string $locale): void
    {
        App::setLocale($locale);

        $doomedVariant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'product_id' => $this->variantA->product_id,
            'uom_id' => $this->integerUom->id,
            'retail_price' => 25.00,
            'is_active' => true,
        ]);

        $draft = PosCheckoutService::make()->holdCart(
            [
                CartItemDTO::fromArray(['variant_id' => $this->variantA->id, 'qty' => 2, 'price_type' => PriceType::Retail->value]),
                CartItemDTO::fromArray(['variant_id' => $doomedVariant->id, 'qty' => 1, 'price_type' => PriceType::Retail->value]),
            ],
            CheckoutMetaDataDTO::fromArray([
                'company_id' => $this->company->id,
                'store_id' => $this->storeA->id,
                'payment_method' => PaymentMethod::Cash->value,
                'hold_reference' => 'Draft With Deleted Line',
            ]),
            $this->companyAdmin->id
        );

        // Simulate missing variant row after draft creation
        Schema::disableForeignKeyConstraints();
        $doomedVariant->delete();
        Schema::enableForeignKeyConstraints();

        // 1. Direct fetchDraftInvoice() warns cashier and includes warning metadata
        $component = Livewire::test(PosTerminal::class);
        $component->call('fetchDraftInvoice', $draft->id)
            ->assertReturned(fn (array $res): bool => $res['success'] === true
                && count($res['data']['cart_items']) === 1
                && $res['data']['cart_items'][0]['variant_id'] === $this->variantA->id
                && $res['data']['has_missing_items_warning'] === true
                && $res['data']['missing_items_count'] === 1)
            ->assertNotified(
                Notification::make()
                    ->warning()
                    ->title(__('pos.draft_missing_items_title'))
                    ->body(__('pos.draft_missing_items_warning', ['count' => 1]))
            );

        // 2. holdAndResumeDraft() emits Step 1 success AND Step 2 missing-items warning notification
        $swapRes = $component->instance()->holdAndResumeDraft(
            [['variant_id' => $this->variantA->id, 'qty' => 1, 'price_type' => PriceType::Retail->value]],
            ['payment_method' => PaymentMethod::Cash->value, 'hold_reference' => 'Active Cart'],
            $draft->id
        );

        $this->assertTrue($swapRes['success']);
        $this->assertTrue($swapRes['data']['resumed_draft']['has_missing_items_warning']);
        $this->assertSame(1, $swapRes['data']['resumed_draft']['missing_items_count']);

        $notifications = new FilamentNotificationsComponent;
        $notifications->mount();
        $mounted = $notifications->notifications->values();
        $this->assertCount(2, $mounted);

        $heldInvoice = SaleInvoice::findOrFail($swapRes['data']['held_invoice_id']);
        $this->assertSame(
            collect(Notification::make()->success()->title(__('pos.cart_held_success'))->body(__('pos.draft_invoice_created', ['number' => $heldInvoice->invoice_number]))->toArray())->except(['id'])->toArray(),
            collect($mounted[0]->toArray())->except(['id'])->toArray()
        );
        $this->assertSame(
            collect(Notification::make()->warning()->title(__('pos.draft_missing_items_title'))->body(__('pos.draft_missing_items_warning', ['count' => 1]))->toArray())->except(['id'])->toArray(),
            collect($mounted[1]->toArray())->except(['id'])->toArray()
        );
    }

    public function test_pos_product_variant_dto_returns_null_image_without_probing_media_queries(): void
    {
        $loadedVariant = $this->variantA->fresh(['product.category', 'store', 'unitOfMeasure', 'barcodes']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $dto = PosProductVariantDTO::fromModel($loadedVariant);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNull($dto->image);
        $this->assertSame([], $queries);
    }

    public function test_pos_checkout_service_operates_without_auth_and_stamps_explicit_user_id(): void
    {
        $cashier = $this->createUserWithPermissions(
            ['access_pos', 'create_sale_invoice', 'update_sale_invoice', 'finalize_sale_invoice'],
            $this->storeA->id
        );
        $otherActor = $this->createUserWithPermissions(['access_pos', 'create_sale_invoice'], $this->storeA->id);

        // 1. Completely unauthenticated context (queue job / CLI / artisan)
        Auth::logout();
        $this->assertNull(auth()->user());

        $meta = CheckoutMetaDataDTO::fromArray([
            'company_id' => $this->company->id,
            'store_id' => $this->storeA->id,
            'payment_method' => PaymentMethod::Cash->value,
            'hold_reference' => 'Headless Hold',
        ]);

        $held = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variantA->id, 'qty' => 2, 'price_type' => PriceType::Retail->value])],
            $meta,
            $cashier->id
        );

        $this->assertSame($cashier->id, $held->created_by);
        $this->assertSame(SaleInvoiceStatus::Draft, $held->status);

        $finalizedHeadless = PosCheckoutService::make()->checkout(
            [CartItemDTO::fromArray(['variant_id' => $this->variantA->id, 'qty' => 1, 'price_type' => PriceType::Retail->value])],
            CheckoutMetaDataDTO::fromArray([
                'company_id' => $this->company->id,
                'store_id' => $this->storeA->id,
                'payment_method' => PaymentMethod::Cash->value,
            ]),
            $cashier->id
        );

        $this->assertSame($cashier->id, $finalizedHeadless->created_by);
        $this->assertSame($cashier->id, $finalizedHeadless->finalized_by);
        $this->assertSame(SaleInvoiceStatus::Finalized, $finalizedHeadless->status);

        // 2. Session auth belongs to otherActor while service is invoked explicitly for $cashier->id
        $this->actingAs($otherActor);

        $delegatedDraft = PosCheckoutService::make()->holdCart(
            [CartItemDTO::fromArray(['variant_id' => $this->variantA->id, 'qty' => 1, 'price_type' => PriceType::Retail->value])],
            $meta,
            $cashier->id
        );
        $delegatedSale = PosCheckoutService::make()->checkout(
            [CartItemDTO::fromArray(['variant_id' => $this->variantA->id, 'qty' => 1, 'price_type' => PriceType::Retail->value])],
            CheckoutMetaDataDTO::fromArray([
                'company_id' => $this->company->id,
                'store_id' => $this->storeA->id,
                'payment_method' => PaymentMethod::Cash->value,
            ]),
            $cashier->id
        );

        $this->assertSame($cashier->id, $delegatedDraft->created_by);
        $this->assertSame($cashier->id, $delegatedSale->created_by);
        $this->assertSame($cashier->id, $delegatedSale->finalized_by);
    }

    public function test_inactive_stores_are_excluded_from_pos_terminal_switching_persistence_and_validation(): void
    {
        Auth::logout();

        $companyLevelAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $companyLevelAdmin->assignRole(Roles::COMPANY_ADMIN->value);
        $this->actingAs($companyLevelAdmin);
        setPermissionsTeamId($this->company->id);

        $inactiveStore = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_en' => 'Closed Outlet',
            'name_ar' => 'فرع مغلق',
            'is_active' => false,
        ]);

        // Pre-seed stale session pointing to a now-inactive store
        $sessionKey = $companyLevelAdmin->posActiveStoreSessionKey();
        session()->put($sessionKey, $inactiveStore->id);

        $component = Livewire::test(PosTerminal::class);

        // Persisted inactive store is evicted and excluded from the switcher list
        $this->assertNull(session($sessionKey));
        $this->assertNotSame($inactiveStore->id, $component->get('storeId'));
        $storeIds = array_column($component->get('storeList'), 'id');
        $this->assertContains($this->storeA->id, $storeIds);
        $this->assertNotContains($inactiveStore->id, $storeIds);

        // Company-level user cannot switch into inactive store
        $component->call('changeStore', $inactiveStore->id)
            ->assertNotified(__('pos.store_not_found'))
            ->assertNoRedirect();
        $this->assertNull(session($sessionKey));

        // Direct createShippingDestination works while storeA is active, then rejects once deactivated
        $component->call('changeStore', $this->storeA->id)->assertRedirect();
        $activeComponent = Livewire::test(PosTerminal::class);
        $shippingRes = $activeComponent->instance()->createShippingDestination([
            'name' => 'Inactive Branch Zone',
            'cost' => 15.00,
        ]);
        $this->assertTrue($shippingRes['success']);

        // Pre-create store-level cashier while storeA is still active (creating new users on inactive stores is blocked)
        $storeACashier = $this->createUserWithPermissions(
            ['access_pos', 'create_sale_invoice', 'finalize_sale_invoice'],
            $this->storeA->id
        );
        $this->actingAs($companyLevelAdmin);
        setPermissionsTeamId($this->company->id);

        $this->storeA->update(['is_active' => false]);

        $inactiveStoreShipRes = $activeComponent->instance()->createShippingDestination([
            'name' => 'Deactivated Store Zone',
            'cost' => 10.00,
        ]);
        $this->assertFalse($inactiveStoreShipRes['success']);
        $this->assertSame(__('deletion.inactive_store_operation_not_allowed'), $inactiveStoreShipRes['message']);

        // Store-level user assigned to a deactivated store has storeId cleared and cannot validate checkout
        $this->actingAs($storeACashier);
        setPermissionsTeamId($this->company->id);

        $cashierComponent = Livewire::test(PosTerminal::class);
        $this->assertNull($cashierComponent->get('storeId'));

        session()->forget('filament.notifications');

        $cashierComponent->call('processCheckout', [
            ['variant_id' => $this->variantA->id, 'qty' => 1, 'price_type' => PriceType::Retail->value],
        ], ['payment_method' => PaymentMethod::Cash->value])
            ->assertNotified(
                Notification::make()
                    ->danger()
                    ->title(__('pos.checkout_failed'))
                    ->body(__('pos.select_store_first'))
            );
    }

    public function test_validate_checkout_payload_and_shipping_destination_enforce_bounds_and_same_company_draft_scope(): void
    {
        $storeBDraft = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->storeB->id,
            'created_by' => $this->companyAdmin->id,
        ]);

        $this->variantA->update([
            'retail_price' => 500.00,
            'retail_is_price_negotiable' => true,
            'min_retail_price' => 0.00,
        ]);

        $component = Livewire::test(PosTerminal::class);
        $validateMethod = new ReflectionMethod(PosTerminal::class, 'validateCheckoutPayload');

        // 1. Same-company draft belonging to Store B is rejected for Store A checkout/hold
        try {
            $validateMethod->invoke(
                $component->instance(),
                [['variant_id' => $this->variantA->id, 'qty' => 1, 'price_type' => PriceType::Retail->value]],
                [
                    'store_id' => $this->storeA->id,
                    'company_id' => $this->company->id,
                    'payment_method' => PaymentMethod::Cash->value,
                    'draft_invoice_id' => $storeBDraft->id,
                ]
            );
            $this->fail('Expected ValidationException for same-company cross-store draft_invoice_id.');
        } catch (ValidationException $e) {
            $this->assertSame(__('pos.draft_not_found'), $e->errors()['meta.draft_invoice_id'][0]);
        }

        // 2. Percentage discounts > 100 fail, while fixed discounts > 100 up to 999999999.99 pass
        try {
            $validateMethod->invoke(
                $component->instance(),
                [[
                    'variant_id' => $this->variantA->id,
                    'qty' => 1,
                    'price_type' => PriceType::Retail->value,
                    'discount_type' => DiscountType::Percentage->value,
                    'discount_amount' => 100.01,
                ]],
                [
                    'store_id' => $this->storeA->id,
                    'company_id' => $this->company->id,
                    'payment_method' => PaymentMethod::Cash->value,
                    'global_discount_type' => DiscountType::Percentage->value,
                    'global_discount_amount' => 150,
                ]
            );
            $this->fail('Expected ValidationException when percentage discounts exceed 100.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cart.0.discount_amount', $e->errors());
            $this->assertArrayHasKey('meta.global_discount_amount', $e->errors());
        }

        $validateMethod->invoke(
            $component->instance(),
            [[
                'variant_id' => $this->variantA->id,
                'qty' => 1,
                'price_type' => PriceType::Retail->value,
                'discount_type' => DiscountType::Fixed->value,
                'discount_amount' => 250,
            ]],
            [
                'store_id' => $this->storeA->id,
                'company_id' => $this->company->id,
                'payment_method' => PaymentMethod::Cash->value,
                'global_discount_type' => DiscountType::Fixed->value,
                'global_discount_amount' => 125,
                'shipping_cost' => 10,
                'extra_items' => [
                    ['name' => 'VIP Packing', 'amount' => 0.01, 'action_type' => ExtraItemActionType::Addition->value],
                ],
            ]
        );

        // 3. Zero extra item amount (gt:0) and oversized monetary amounts (> 999999999.99) fail
        try {
            $validateMethod->invoke(
                $component->instance(),
                [[
                    'variant_id' => $this->variantA->id,
                    'qty' => 1,
                    'price_type' => PriceType::Retail->value,
                    'discount_type' => DiscountType::Fixed->value,
                    'discount_amount' => 1000000000.00,
                ]],
                [
                    'store_id' => $this->storeA->id,
                    'company_id' => $this->company->id,
                    'payment_method' => PaymentMethod::Cash->value,
                    'global_discount_type' => DiscountType::Fixed->value,
                    'global_discount_amount' => 1000000000.00,
                    'shipping_cost' => 1000000000.00,
                    'extra_items' => [
                        ['name' => 'Zero Fee', 'amount' => 0, 'action_type' => ExtraItemActionType::Addition->value],
                        ['name' => 'Huge Fee', 'amount' => 1000000000.00, 'action_type' => ExtraItemActionType::Addition->value],
                    ],
                ]
            );
            $this->fail('Expected ValidationException for zero extra item amount and over-max money fields.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cart.0.discount_amount', $e->errors());
            $this->assertArrayHasKey('meta.global_discount_amount', $e->errors());
            $this->assertArrayHasKey('meta.shipping_cost', $e->errors());
            $this->assertArrayHasKey('meta.extra_items.0.amount', $e->errors());
            $this->assertArrayHasKey('meta.extra_items.1.amount', $e->errors());
        }

        // 4. Shipping destination cost above 999999999.99 is rejected cleanly
        $shipRes = $component->instance()->createShippingDestination([
            'name' => 'Overflow Destination',
            'cost' => 1000000000.00,
        ]);
        $this->assertFalse($shipRes['success']);
        $this->assertArrayHasKey('cost', $shipRes['errors']);
    }

    public function test_pos_terminal_denies_tenantless_users_including_super_admin_and_safely_defaults_currency_symbol(): void
    {
        $tenantlessSuperAdmin = new class extends User
        {
            public function isSuperAdmin(): bool
            {
                return true;
            }

            public function can($abilities, $arguments = []): bool
            {
                return true;
            }
        };
        $tenantlessSuperAdmin->id = 99999;
        $tenantlessSuperAdmin->company_id = null;

        $this->actingAs($tenantlessSuperAdmin);
        $this->assertFalse(PosTerminal::canAccess());

        // Also guard refreshStoreContext() when $user->company relation is unset
        $this->actingAs($this->companyAdmin);
        setPermissionsTeamId($this->company->id);

        $component = Livewire::test(PosTerminal::class);
        $instance = $component->instance();
        $instance->user->setRelation('company', null);

        (new ReflectionMethod(PosTerminal::class, 'refreshStoreContext'))->invoke($instance);
        $this->assertSame('$', $instance->currencySymbol);
    }

    #[DataProvider('localeProvider')]
    public function test_hold_cart_displays_created_or_updated_copy_matching_draft_mode_in_english_and_arabic(string $locale): void
    {
        App::setLocale($locale);

        $component = Livewire::test(PosTerminal::class);

        // 1. New hold shows draft_invoice_created
        $component->call('holdCart', [
            ['variant_id' => $this->variantA->id, 'qty' => 2, 'price_type' => PriceType::Retail->value],
        ], [
            'payment_method' => PaymentMethod::Cash->value,
            'hold_reference' => 'Fresh Hold',
        ])->assertDispatched('cart-held-successful');

        $draft = SaleInvoice::query()->filterByStore($this->storeA->id)->draft()->latest('id')->firstOrFail();

        $component->assertNotified(
            Notification::make()
                ->success()
                ->title(__('pos.cart_held_success'))
                ->body(__('pos.draft_invoice_created', ['number' => $draft->invoice_number]))
        );

        session()->forget('filament.notifications');

        // 2. Updating the same draft shows draft_invoice_updated
        $component->call('holdCart', [
            ['variant_id' => $this->variantA->id, 'qty' => 3, 'price_type' => PriceType::Retail->value],
        ], [
            'payment_method' => PaymentMethod::Cash->value,
            'draft_invoice_id' => $draft->id,
            'hold_reference' => 'Updated Hold',
        ])->assertDispatched('cart-held-successful');

        $component->assertNotified(
            Notification::make()
                ->success()
                ->title(__('pos.cart_held_success'))
                ->body(__('pos.draft_invoice_updated', ['number' => $draft->invoice_number]))
        );
    }
}
