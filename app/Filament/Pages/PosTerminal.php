<?php

namespace App\Filament\Pages;

use App\DTOs\Checkout\CartItemDTO;
use App\DTOs\Checkout\CheckoutMetaDataDTO;
use App\DTOs\Pos\PosProductVariantDTO;
use App\Enums\BarcodeScanStatus;
use App\Enums\CashMovementType;
use App\Enums\DiscountType;
use App\Enums\ExtraItemActionType;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\SoundType;
use App\Exceptions\BusinessLogicException;
use App\Filament\Resources\SaleReturnInvoices\SaleReturnInvoiceResource;
use App\Models\CashShift;
use App\Models\Customer;
use App\Models\InvoiceExtraItemPreset;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Models\User;
use App\Services\BarcodeLookupService;
use App\Services\CashShiftService;
use App\Services\LocaleService;
use App\Services\PosCheckoutService;
use App\Services\UnitOfMeasureService;
use App\Support\RpcResponse;
use BackedEnum;
use BezhanSalleh\LanguageSwitch\LanguageSwitch;
use Exception;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;
use Throwable;

/**
 * @property-read User $user
 */
class PosTerminal extends Page
{
    use WithPagination;

    /**
     * Single source of truth for POS Terminal keyboard shortcuts.
     *
     * @var array<string, string>
     */
    public const array SHORTCUTS = [
        'barcode' => 'F2',
        'search' => 'F3',
        'clear_cart' => 'F4',
        'held_carts' => 'F6',
        'held_carts_alt' => 'Alt+H',
        'hold_cart' => 'F8',
        'sale_return' => 'F9',
    ];

    public bool $isProcessing = false;

    public string $search = '';

    public ?int $categoryId = null;

    #[Locked]
    public ?int $storeId = null;

    public string $storeName = '';

    public string $currencySymbol = '';

    public array $storeList = [];

    public array $categoryList = [];

    public array $customerList = [];

    public array $shippingDestinationList = [];

    public array $paymentMethodList = [];

    public int $heldCartsCount = 0;

    #[Locked]
    public bool $requireOpenShift = false;

    #[Locked]
    public bool $backOfficeRequireOpenShift = false;

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $activeShift = null;

    /** @var array<int, array<string, mixed>> */
    #[Locked]
    public array $activeShiftMovements = [];

    public ?int $perPage = 10;

    protected static ?string $slug = 'pos';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-computer-desktop';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.pos-terminal';

    // Use base layout to hide the standard panel sidebar and topbar for true full screen
    protected static string $layout = 'filament-panels::components.layout.base';

    public static function getNavigationLabel(): string
    {
        return __('pos.terminal');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('pos.register');
    }

    public function getTitle(): string|Htmlable
    {
        return __('pos.terminal');
    }

    public function getHeading(): string|Htmlable
    {
        return ''; // Hide default heading to save space
    }

    public function getBreadcrumbs(): array
    {
        return []; // Hide breadcrumbs to save space
    }

    public static function canAccess(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        if (! $user || ! $user->can('access_pos')) {
            return false;
        }

        if (! $user->isSuperAdmin() && blank($user->company_id)) {
            return false;
        }

        return true;
    }

    #[Computed]
    public function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    #[Computed]
    public function canCheckout(): bool
    {
        return $this->user->can('access_pos')
            && ($this->user->can('create_sale_invoice') || $this->user->can('update_sale_invoice'))
            && $this->user->can('finalize_sale_invoice');
    }

    #[Computed]
    public function canHoldCart(): bool
    {
        return $this->user->can('access_pos')
            && ($this->user->can('create_sale_invoice') || $this->user->can('update_sale_invoice'));
    }

    #[Computed]
    public function canDiscardDraft(): bool
    {
        return $this->user->can('access_pos')
            && $this->user->can('delete_sale_invoice');
    }

    #[Computed]
    public function canCreateCustomer(): bool
    {
        return $this->user->can('access_pos')
            && $this->user->can('create_customer');
    }

    #[Computed]
    public function canCreateShippingDestination(): bool
    {
        return $this->user->can('access_pos')
            && $this->user->can('create_shipping_destination');
    }

    #[Computed]
    public function canPrintReceipt(): bool
    {
        return $this->user->can('view_sale_invoice');
    }

    #[Computed]
    public function canManageOwnShift(): bool
    {
        return $this->user->can('access_pos')
            && $this->user->can('manage_own_cash_shift');
    }

    #[Computed]
    public function canViewShiftSummary(): bool
    {
        return $this->user->can('view_cash_shift');
    }

    #[Computed]
    public function canCreateSaleReturn(): bool
    {
        return $this->user->can('access_pos')
            && $this->user->can('create_sale_return');
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->refreshStoreContext($this->resolvePersistedStoreId());
    }

    /**
     * Switch the active POS interface language and reload the terminal in the chosen locale.
     */
    public function switchLocale(string $locale): void
    {
        if (! static::canAccess()) {
            return;
        }

        app(LocaleService::class)->setCurrentLocale($locale);
        LanguageSwitch::switchLocale(LocaleService::getCurrentLocale());

        $this->redirect(static::getUrl(), navigate: false);
    }

    /**
     * Switch active store context for company-level users.
     *
     * ### Transaction Boundary: None (Read-Only)
     * - **Manages Transaction:** No. Pure context and authorization query.
     */
    public function changeStore(int $newStoreId): void
    {
        try {
            if (! static::canAccess() || ! $this->user->isCompanyLevel()) {
                return; // Unauthorized or store-level users cannot switch stores
            }
            // Tenant boundary validation: Ensure the store belongs to the user's company
            $storeExists = Store::query()
                ->where('id', $newStoreId)
                ->exists();
            if (! $storeExists) {
                Notification::make()
                    ->danger()
                    ->title(__('pos.store_not_found'))
                    ->send();

                $this->dispatchSound(SoundType::Error);

                return;
            }

            session()->put($this->selectedStoreSessionKey(), $newStoreId);

            $this->redirect(static::getUrl(), navigate: false);
        } catch (Throwable $e) {
            Log::error('POS Change Store Failed', [
                'new_store_id' => $newStoreId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            Notification::make()
                ->danger()
                ->title(__('pos.store_switch_failed'))
                ->body($e->getMessage())
                ->send();

            $this->dispatchSound(SoundType::Error);
        }
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingCategoryId(): void
    {
        $this->resetPage();
    }

    protected function getViewData(): array
    {
        $paginatedVariants = $this->paginatedVariants();

        // Transform the collection items while keeping the paginator intact
        $paginatedVariants->getCollection()->transform(
            static fn (ProductVariant $variant): array => PosProductVariantDTO::fromModel($variant)->toArray()
        );

        return [
            'products' => $paginatedVariants,
        ];
    }

    /**
     * Look up an exact barcode for immediate cart addition from a USB scanner or keyboard Enter.
     *
     * ### Transaction Boundary: None (Read-Only)
     * - **Manages Transaction:** No. Executes an exact B-Tree lookup on `product_barcodes.barcode`.
     * - **Notifications:** Intentionally omits Filament toast spam so high-speed consecutive scans
     *   render through the inline `aria-live` status strip and audio engine.
     * - **Return:** Standardized RpcResponse envelope.
     *
     * @return array<string, mixed>
     */
    public function scanBarcode(string $barcode): array
    {
        if (! $this->authorizeAction(['access_pos'], sendNotification: false)) {
            return RpcResponse::error(message: __('pos.unauthorized_action'));
        }

        if (! $this->storeId) {
            return RpcResponse::error(message: __('pos.select_store_first'));
        }

        $service = BarcodeLookupService::make();
        $normalized = $service->normalize($barcode);

        $validator = validator(
            ['barcode' => $normalized],
            ['barcode' => ['required', 'string', 'max:255']],
            ['barcode.required' => __('pos.barcode_empty')]
        );

        if ($validator->fails()) {
            return RpcResponse::fromValidator($validator);
        }

        try {
            $result = $service->lookup($normalized, (int) $this->storeId);

            return match ($result->status) {
                BarcodeScanStatus::Found => RpcResponse::success(data: [
                    'status' => BarcodeScanStatus::Found->value,
                    'barcode' => $result->barcode,
                    'product' => PosProductVariantDTO::fromModel($result->variant)->toArray(),
                ]),
                BarcodeScanStatus::OutOfStock => RpcResponse::error(
                    message: __('pos.barcode_out_of_stock', ['name' => $result->productName()]),
                    data: [
                        'status' => BarcodeScanStatus::OutOfStock->value,
                        'barcode' => $result->barcode,
                        'product_name' => $result->productName(),
                        'stock' => $result->stock(),
                    ]
                ),
                BarcodeScanStatus::Inactive => RpcResponse::error(
                    message: __('pos.barcode_product_inactive', ['name' => $result->productName()]),
                    data: [
                        'status' => BarcodeScanStatus::Inactive->value,
                        'barcode' => $result->barcode,
                        'product_name' => $result->productName(),
                    ]
                ),
                BarcodeScanStatus::NotFound => RpcResponse::error(
                    message: __('pos.barcode_not_found', ['barcode' => $result->barcode]),
                    data: [
                        'status' => BarcodeScanStatus::NotFound->value,
                        'barcode' => $result->barcode,
                    ]
                ),
            };
        } catch (Throwable $e) {
            $this->logUnexpectedException('POS Scan Barcode Failed', $e, ['barcode' => $normalized]);

            return RpcResponse::error(message: __('pos.unexpected_error'));
        }
    }

    /**
     * Process checkout for the active POS cart.
     *
     * ### Transaction Boundary: Delegated (Boundary: `delegated`)
     * - **Manages Transaction:** Delegated to `PosCheckoutService::checkout()`.
     * - **Exception Handling:** Catches all exceptions, dispatches a localized danger notification toast,
     *   and returns gracefully to preserve the Livewire component state without crashing.
     *
     * @param array<int, array{
     *     variant_id: int,
     *     qty: float|int,
     *     price_type: string,
     *     discount_amount?: float|int|null,
     *     discount_type?: string|null
     * }> $cartData Raw cart items payload from Alpine.js client.
     * @param array{
     *     store_id?: int|null,
     *     customer_id?: int|null,
     *     payment_method?: string|null,
     *     global_discount_amount?: float|int|null,
     *     global_discount_type?: string|null,
     *     shipping_destination_id?: int|null,
     *     shipping_cost?: float|int|null,
     *     shipping_address?: string|null,
     *     draft_invoice_id?: int|null,
     *     hold_reference?: string|null,
     *     extra_items?: array<int, array{
     *         presetId?: string|int|null,
     *         name: string,
     *         amount: float|int,
     *         action_type?: string|null,
     *         notes?: string|null
     *     }>
     * } $metaData Checkout metadata payload from Alpine.js client.
     */
    public function processCheckout(array $cartData, array $metaData): void
    {
        $draftPermission = filled($metaData['draft_invoice_id'] ?? null)
            ? 'update_sale_invoice'
            : 'create_sale_invoice';

        if (! $this->authorizeAction([$draftPermission, 'finalize_sale_invoice'], __('pos.checkout_failed'), dispatchErrorSound: true)) {
            return;
        }

        try {
            if (! $this->storeId) {
                throw new Exception(__('pos.select_store_first'));
            }

            $metaData['store_id'] = $this->storeId;
            $metaData['company_id'] = $this->user->company_id;

            $this->validateCheckoutPayload($cartData, $metaData);

            $cartItems = array_map(fn (array $item): CartItemDTO => CartItemDTO::fromArray($item), $cartData);
            $metaDto = CheckoutMetaDataDTO::fromArray($metaData);

            $invoice = PosCheckoutService::make()->checkout($cartItems, $metaDto, $this->user->id);

            Notification::make()
                ->success()
                ->title(__('pos.checkout_success'))
                ->send();

            $this->heldCartsCount = $this->storeId
                ? SaleInvoice::query()->filterByStore($this->storeId)->draft()->count()
                : 0;

            // Tell Alpine to reset the cart and show success modal
            $this->dispatch('checkout-successful', [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'total' => (float) $invoice->total_amount,
            ]);

        } catch (BusinessLogicException $e) {
            $this->refreshActiveShiftState();

            Notification::make()
                ->danger()
                ->title($e->getTitle())
                ->body($e->getMessage())
                ->send();

            $this->dispatchSound(SoundType::Error);

            return;
        } catch (ValidationException $e) {
            $errorMessage = $e->validator->errors()->first();

            Notification::make()
                ->danger()
                ->title(__('pos.checkout_failed'))
                ->body($errorMessage)
                ->send();

            $this->dispatchSound(SoundType::Error);

            return;
        } catch (Throwable $e) {
            Log::error('POS Checkout Failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);

            Notification::make()
                ->danger()
                ->title(__('pos.checkout_failed'))
                ->body($e->getMessage())
                ->send();

            $this->dispatchSound(SoundType::Error);

            return;
        }

    }

    /**
     * Put the active POS cart on hold as a draft invoice.
     *
     * ### Transaction Boundary: Delegated (Boundary: `delegated`)
     * - **Manages Transaction:** Delegated to `PosCheckoutService::holdCart()`.
     * - **Exception Handling:** Catches all exceptions, dispatches a localized danger notification toast,
     *   and returns gracefully to keep the cashier cart active for corrections.
     *
     * @param array<int, array{
     *     variant_id: int,
     *     qty: float|int,
     *     price_type: string,
     *     discount_amount?: float|int|null,
     *     discount_type?: string|null
     * }> $cartData Raw cart items payload from Alpine.js client.
     * @param array{
     *     store_id?: int|null,
     *     customer_id?: int|null,
     *     payment_method?: string|null,
     *     global_discount_amount?: float|int|null,
     *     global_discount_type?: string|null,
     *     shipping_destination_id?: int|null,
     *     shipping_cost?: float|int|null,
     *     shipping_address?: string|null,
     *     draft_invoice_id?: int|null,
     *     hold_reference?: string|null,
     *     extra_items?: array<int, array{
     *         presetId?: string|int|null,
     *         name: string,
     *         amount: float|int,
     *         action_type?: string|null,
     *         notes?: string|null
     *     }>
     * } $metaData Checkout metadata payload from Alpine.js client.
     */
    public function holdCart(array $cartData, array $metaData): void
    {
        $draftPermission = filled($metaData['draft_invoice_id'] ?? null)
            ? 'update_sale_invoice'
            : 'create_sale_invoice';

        if (! $this->authorizeAction([$draftPermission], __('pos.cart_hold_failed'), dispatchErrorSound: true)) {
            return;
        }

        try {
            if (! $this->storeId) {
                throw new Exception(__('pos.select_store_first'));
            }

            $metaData['store_id'] = (int) $this->storeId;
            $metaData['company_id'] = (int) $this->user->company_id;

            $this->validateCheckoutPayload($cartData, $metaData);

            $cartItems = array_map(fn (array $item): CartItemDTO => CartItemDTO::fromArray($item), $cartData);
            $metaDto = CheckoutMetaDataDTO::fromArray($metaData);

            $invoice = PosCheckoutService::make()->holdCart($cartItems, $metaDto);

            Notification::make()
                ->success()
                ->title(__('pos.cart_held_success'))
                ->body(__('pos.draft_invoice_created', ['number' => $invoice->invoice_number]))
                ->send();

            $this->heldCartsCount = $this->storeId
                ? SaleInvoice::query()->filterByStore($this->storeId)->draft()->count()
                : 0;

            $this->dispatch('cart-held-successful', [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'hold_reference' => $invoice->hold_reference,
                'total' => (float) $invoice->total_amount,
            ]);

        } catch (BusinessLogicException $e) {
            Notification::make()
                ->danger()
                ->title($e->getTitle())
                ->body($e->getMessage())
                ->send();

            $this->dispatchSound(SoundType::Error);

            return;
        } catch (ValidationException $e) {
            $errorMessage = $e->validator->errors()->first();

            Notification::make()
                ->danger()
                ->title(__('pos.cart_hold_failed'))
                ->body($errorMessage)
                ->send();

            $this->dispatchSound(SoundType::Error);

            return;
        } catch (Throwable $e) {
            Log::error('POS Hold Cart Failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);

            Notification::make()
                ->danger()
                ->title(__('pos.cart_hold_failed'))
                ->body($e->getMessage())
                ->send();

            $this->dispatchSound(SoundType::Error);

            return;
        }
    }

    /**
     * Hold the active POS cart and attempt to fetch a target held draft for rehydration.
     *
     * ### Transaction Boundary & Two-Step Partial-Success Contract
     * - **Step 1 — Hold Active Cart (`PosCheckoutService::holdCart()`):** Runs in its own
     *   `DB::transaction()`. If holding fails (validation, stock, wholesale, or permission),
     *   nothing is written and `RpcResponse::error(..., data: null)` is returned so Alpine keeps
     *   the active cart intact on screen for correction.
     * - **Step 2 — Resume Target Draft (`PosCheckoutService::getDraftInvoiceForRehydration()`):**
     *   Runs only after Step 1 commits. Intentionally **not** wrapped in Step 1's transaction:
     *   if `$resumeDraftId` was finalized or discarded concurrently, rolling back the cashier's
     *   already-requested hold would be poor UX.
     *
     * ### Why `held_invoice_id` and `resumed_draft` Are Returned This Way
     * - **`held_invoice_id` (present whenever Step 1 commits, even on Step 2 `success: false`):**
     *   Because `success: false` alone cannot distinguish *"hold failed"* from *"hold succeeded,
     *   resume failed"*, Alpine checks `data.held_invoice_id` to (1) trigger `printDraftSlip()` when
     *   `shouldPrintHeldSlip` is enabled and (2) run `clearCart()` when Step 2 fails so the UI
     *   does not retain a stale copy of the newly held draft.
     * - **`resumed_draft` (array on full success, explicitly `null` on Step 2 failure):** Carries
     *   the target draft's rehydrated payload (`id`, refreshed prices, live stock warnings) so
     *   Alpine can swap it into the register via `applyDraftToCart()` in a single round-trip.
     *
     * @param  array<int, array{
     *     variant_id: int,
     *     qty: float|int,
     *     price_type: string,
     *     discount_amount?: float|int|null,
     *     discount_type?: string|null
     * }>  $cartData  Raw cart items payload from Alpine.js client.
     * @param  array{
     *     store_id?: int|null,
     *     customer_id?: int|null,
     *     payment_method?: string|null,
     *     global_discount_amount?: float|int|null,
     *     global_discount_type?: string|null,
     *     shipping_destination_id?: int|null,
     *     shipping_cost?: float|int|null,
     *     shipping_address?: string|null,
     *     draft_invoice_id?: int|null,
     *     hold_reference?: string|null,
     *     extra_items?: array<int, array{
     *         presetId?: string|int|null,
     *         name: string,
     *         amount: float|int,
     *         action_type?: string|null,
     *         notes?: string|null
     *     }>
     * }  $metaData  Checkout metadata payload from Alpine.js client.
     * @param  int  $resumeDraftId  ID of the held draft invoice to rehydrate into the POS terminal.
     * @return array{
     *     success: bool,
     *     data: array{resumed_draft: array<string, mixed>|null, held_invoice_id: int}|null,
     *     message: ?string,
     *     errors: array<string, array<int, string>>
     * }
     */
    public function holdAndResumeDraft(array $cartData, array $metaData, int $resumeDraftId): array
    {
        $draftPermission = filled($metaData['draft_invoice_id'] ?? null)
            ? 'update_sale_invoice'
            : 'create_sale_invoice';

        if (! $this->authorizeAction([$draftPermission], __('pos.cart_hold_failed'))) {
            return RpcResponse::error(message: __('pos.unauthorized_action'));
        }

        if (! $this->storeId) {
            $message = __('pos.select_store_first');
            Notification::make()
                ->danger()
                ->title($message)
                ->send();

            return RpcResponse::error(message: $message);
        }

        // Step 1: Hold the active cart
        try {
            $metaData['store_id'] = (int) $this->storeId;
            $metaData['company_id'] = (int) $this->user->company_id;

            $this->validateCheckoutPayload($cartData, $metaData);

            $cartItems = array_map(fn (array $item): CartItemDTO => CartItemDTO::fromArray($item), $cartData);
            $metaDto = CheckoutMetaDataDTO::fromArray($metaData);

            $heldInvoice = PosCheckoutService::make()->holdCart($cartItems, $metaDto);
        } catch (BusinessLogicException $e) {
            Log::warning('POS Hold and Resume Hold Step Rejected', [
                'company_id' => $this->user->company_id,
                'store_id' => $this->storeId,
                'user_id' => $this->user->id,
                'draft_invoice_id' => $metaData['draft_invoice_id'] ?? null,
                'resume_draft_id' => $resumeDraftId,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            Notification::make()
                ->danger()
                ->title($e->getTitle())
                ->body($e->getMessage())
                ->send();

            return RpcResponse::error(message: $e->getMessage());
        } catch (ValidationException $e) {
            $errorMessage = $e->validator->errors()->first();

            Notification::make()
                ->danger()
                ->title(__('pos.cart_hold_failed'))
                ->body($errorMessage)
                ->send();

            return RpcResponse::error(message: $errorMessage);
        } catch (Throwable $e) {
            $this->logUnexpectedException('POS Hold and Resume Hold Step Failed', $e, [
                'draft_invoice_id' => $metaData['draft_invoice_id'] ?? null,
                'resume_draft_id' => $resumeDraftId,
            ]);

            Notification::make()
                ->danger()
                ->title(__('pos.cart_hold_failed'))
                ->body(__('pos.unexpected_error'))
                ->send();

            return RpcResponse::error(message: __('pos.unexpected_error'));
        }

        // Step 1 committed: notify and sync held Carts count immediately
        Notification::make()
            ->success()
            ->title(__('pos.cart_held_success'))
            ->body(__('pos.draft_invoice_created', ['number' => $heldInvoice->invoice_number]))
            ->send();

        $this->heldCartsCount = SaleInvoice::query()->filterByStore($this->storeId)->draft()->count();

        // Step 2: Fetch the target draft; keep held_invoice_id in error data so Alpine clears the held cart.
        try {
            $draftData = PosCheckoutService::make()->getDraftInvoiceForRehydration($resumeDraftId, (int) $this->storeId);

            return RpcResponse::success(data: [
                'resumed_draft' => $draftData,
                'held_invoice_id' => $heldInvoice->id,
            ]);
        } catch (BusinessLogicException $e) {
            Log::warning('POS Hold and Resume Target Unavailable', [
                'company_id' => $this->user->company_id,
                'store_id' => $this->storeId,
                'user_id' => $this->user->id,
                'held_invoice_id' => $heldInvoice->id,
                'resume_draft_id' => $resumeDraftId,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            // Warning (not danger) because Step 1 committed and the cashier's active cart is safely held.
            Notification::make()
                ->warning()
                ->title($e->getTitle())
                ->body($e->getMessage())
                ->send();

            return RpcResponse::error(
                message: $e->getMessage(),
                data: [
                    'resumed_draft' => null,
                    'held_invoice_id' => $heldInvoice->id,
                ]
            );
        } catch (Throwable $e) {
            $this->logUnexpectedException('POS Hold and Resume Target Failed', $e, [
                'held_invoice_id' => $heldInvoice->id,
                'resume_draft_id' => $resumeDraftId,
            ]);

            Notification::make()
                ->warning()
                ->title(__('pos.draft_resume_failed'))
                ->body(__('pos.unexpected_error'))
                ->send();

            return RpcResponse::error(
                message: __('pos.unexpected_error'),
                data: [
                    'resumed_draft' => null,
                    'held_invoice_id' => $heldInvoice->id,
                ]
            );
        }
    }

    /**
     * Validate the cart and checkout metadata payload before DTO transformation.
     *
     * ### Transaction Boundary: None (Read-Only)
     * - **Manages Transaction:** No. Pure validation helper.
     *
     * @param  array<int, mixed>  $cartData
     * @param  array<string, mixed>  $metaData
     *
     * @throws ValidationException
     */
    protected function validateCheckoutPayload(array $cartData, array $metaData): void
    {
        $companyId = (int) $this->user->company_id;
        $storeId = (int) ($this->user->isStoreLevel() ? $this->user->store_id : $this->storeId);

        validator(
            [
                'cart' => $cartData,
                'meta' => $metaData,
            ],
            [
                'cart' => ['required', 'array', 'min:1'],
                'cart.*.variant_id' => ['required', 'integer', 'distinct', Rule::exists('product_variants', 'id')->where('company_id', $companyId)->where('store_id', $storeId)],
                'cart.*.qty' => ['required', 'numeric', 'gt:0'],
                'cart.*.price_type' => ['required', Rule::enum(PriceType::class)],
                'cart.*.discount_amount' => ['required_with:cart.*.discount_type', 'nullable', 'numeric', 'min:0'],
                'cart.*.discount_type' => ['required_with:cart.*.discount_amount', 'nullable', Rule::enum(DiscountType::class)],

                'meta.store_id' => [
                    'required',
                    'integer',
                    Rule::in([$storeId]),
                    Rule::exists('stores', 'id')->where('company_id', $companyId),
                ],
                'meta.company_id' => [
                    'required',
                    'integer',
                    Rule::in([$companyId]),
                    'exists:companies,id',
                ],
                'meta.customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('company_id', $companyId)],
                'meta.payment_method' => ['required', Rule::enum(PaymentMethod::class)],
                'meta.global_discount_amount' => ['required_with:meta.global_discount_type', 'nullable', 'numeric', 'min:0'],
                'meta.global_discount_type' => ['required_with:meta.global_discount_amount', 'nullable', Rule::enum(DiscountType::class)],
                'meta.shipping_destination_id' => ['nullable', 'integer', Rule::exists('shipping_destinations', 'id')->where('company_id', $companyId)->where('store_id', $storeId)],
                'meta.shipping_cost' => ['nullable', 'numeric', 'min:0'],
                'meta.shipping_address' => ['nullable', 'string', 'max:65535'],
                'meta.draft_invoice_id' => ['nullable', 'integer', Rule::exists('sale_invoices', 'id')->where('company_id', $companyId)],
                'meta.hold_reference' => ['nullable', 'string', 'max:255'],
                'meta.extra_items' => ['nullable', 'array'],
                'meta.extra_items.*.name' => ['required', 'string', 'max:255'],
                'meta.extra_items.*.amount' => ['required', 'numeric', 'min:0'],
                'meta.extra_items.*.action_type' => ['required', Rule::enum(ExtraItemActionType::class)],
                'meta.extra_items.*.notes' => ['nullable', 'string', 'max:65535'],
            ],
            [
                'cart.required' => __('pos.cart_empty'),
                'cart.min' => __('pos.cart_empty'),
                'meta.store_id.required' => __('pos.select_store_first'),
                'meta.store_id.in' => __('pos.store_not_found'),
                'meta.store_id.exists' => __('pos.store_not_found'),
                'meta.draft_invoice_id.exists' => __('pos.draft_not_found'),
            ]
        )->validate();

        $variantIds = array_values(array_unique(array_map(
            static fn (array $item): int => (int) $item['variant_id'],
            $cartData
        )));

        $variantsById = ProductVariant::query()
            ->filterByStore($storeId)
            ->whereIn('id', $variantIds)
            ->with(['product', 'unitOfMeasure'])
            ->get()
            ->keyBy('id');

        $uomService = UnitOfMeasureService::make();

        foreach ($cartData as $index => $item) {
            /** @var ProductVariant|null $variant */
            $variant = $variantsById->get((int) $item['variant_id']);
            if (! $variant || ! $variant->unitOfMeasure) {
                continue;
            }

            if ($error = $uomService->validateQuantity($variant->unitOfMeasure, (float) $item['qty'], $variant->full_qualified_name)) {
                throw ValidationException::withMessages([
                    "cart.{$index}.qty" => $error,
                ]);
            }
        }
    }

    /**
     * Create a new shipping destination for the active store via RPC.
     *
     * ### Transaction Boundary: Self-Contained (Boundary: `self`)
     * - **Manages Transaction:** Yes (`DB::transaction`).
     * - **State Isolation:** Public component property (`$this->shippingDestinationList`) is only
     *   mutated after the database transaction successfully commits.
     * - **Return:** Standardized RpcResponse envelope.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createShippingDestination(array $data): array
    {
        if (! $this->authorizeAction(['create_shipping_destination'], __('pos.operation_failed'))) {
            return RpcResponse::error(message: __('pos.unauthorized_action'));
        }

        $validator = validator(
            array_merge($data, ['store_id' => $this->storeId]),
            [
                'store_id' => ['required', 'integer', Rule::exists('stores', 'id')->where('company_id', $this->user->company_id)],
                'name' => ['required', 'string', 'max:255'],
                'cost' => ['required', 'numeric', 'min:0'],
            ],
            [
                'store_id.required' => __('pos.select_store_first'),
                'store_id.exists' => __('pos.store_not_found'),
                'name.required' => __('pos.destination_name_required'),
                'cost.required' => __('pos.cost_required'),
                'cost.numeric' => __('pos.cost_must_be_number'),
                'cost.min' => __('pos.cost_must_be_positive'),
            ]
        );

        if ($validator->fails()) {
            return RpcResponse::fromValidator($validator);
        }

        $validated = $this->sanitizeValidatedInput($validator->validated());

        try {
            $result = DB::transaction(function () use ($validated) {
                $destination = ShippingDestination::create([
                    'company_id' => $this->user->company_id,
                    'store_id' => $validated['store_id'],
                    'name' => $validated['name'],
                    'cost' => (float) $validated['cost'],
                    'is_active' => true,
                ]);

                return [
                    'id' => $destination->id,
                    'name' => $destination->name,
                    'cost' => (float) $destination->cost,
                ];
            });

            $this->shippingDestinationList[] = $result;

            Notification::make()
                ->title(__('pos.destination_created_successfully'))
                ->success()
                ->send();

            return RpcResponse::success(data: $result);
        } catch (Throwable $e) {
            Log::error('POS Create Shipping Destination Failed', [
                'store_id' => $this->storeId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return RpcResponse::error(message: $e->getMessage());
        }
    }

    /**
     * Create a new customer for the active company via RPC.
     *
     * ### Transaction Boundary: Self-Contained (Boundary: `self`)
     * - **Manages Transaction:** Yes (`DB::transaction`).
     * - **State Isolation:** Public component property (`$this->customerList`) is only
     *   mutated after the database transaction successfully commits.
     * - **Return:** Standardized RpcResponse envelope.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createCustomer(array $data): array
    {
        if (! $this->authorizeAction(['create_customer'], __('pos.operation_failed'))) {
            return RpcResponse::error(message: __('pos.unauthorized_action'));
        }

        $validator = validator($data, [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:65535'],
        ]);

        if ($validator->fails()) {
            return RpcResponse::fromValidator($validator);
        }

        $validated = $this->sanitizeValidatedInput($validator->validated());

        try {
            $result = DB::transaction(function () use ($validated) {
                $customer = Customer::create([
                    'company_id' => $this->user->company_id,
                    'name' => $validated['name'],
                    'phone' => $validated['phone'] ?? null,
                    'email' => $validated['email'] ?? null,
                    'address' => $validated['address'] ?? null,
                    'is_active' => true,
                ]);

                return [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'phone' => $customer->phone,
                    'email' => $customer->email,
                    'address' => $customer->address,
                ];
            });

            $this->customerList[] = $result;

            Notification::make()
                ->title(__('pos.customer_created_successfully'))
                ->success()
                ->send();

            return RpcResponse::success(data: $result);
        } catch (Throwable $e) {
            Log::error('POS Create Customer Failed', [
                'company_id' => $this->user->company_id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return RpcResponse::error(message: $e->getMessage());
        }
    }

    /**
     * Retrieve active extra item presets for the current store.
     *
     * ### Transaction Boundary: None (Read-Only)
     * - **Manages Transaction:** No. Read-only database query.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getExtraItemPresets(): array
    {
        if (! static::canAccess() || ! $this->storeId) {
            return [];
        }

        try {
            return InvoiceExtraItemPreset::query()
                ->forSaleInvoice()
                ->active()
                ->filterByStore($this->storeId)
                ->get(['id', 'name', 'action_type', 'amount', 'notes'])
                ->toArray();
        } catch (Throwable $e) {
            Log::error('POS Get Extra Item Presets Failed', [
                'store_id' => $this->storeId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            Notification::make()
                ->danger()
                ->title(__('pos.extra_item_presets_load_failed'))
                ->body(__('pos.extra_item_presets_load_failed_hint'))
                ->send();

            return [];
        }
    }

    /**
     * Retrieve held/draft invoices for the active store via RPC, optionally filtered by search.
     *
     * ### Transaction Boundary: None (Read-Only)
     * - **Manages Transaction:** No. Read query delegated to `PosCheckoutService::getHeldInvoices()`.
     * - **Side Effects:** Updates `$this->heldCartsCount` when search term is empty.
     */
    public function getHeldInvoices(?string $search = null): array
    {
        if (! $this->authorizeAction(['access_pos'], __('pos.held_invoices_load_failed'))) {
            return RpcResponse::error(message: __('pos.unauthorized_action'));
        }

        if (! $this->storeId) {
            $message = __('pos.select_store_first');
            Notification::make()
                ->danger()
                ->title($message)
                ->send();

            return RpcResponse::error($message);
        }

        try {
            $heldInvoices = PosCheckoutService::make()->getHeldInvoices($this->storeId, $search);

            if (blank($search)) {
                $this->heldCartsCount = SaleInvoice::query()->filterByStore($this->storeId)->draft()->count();
            }

            return RpcResponse::success(data: $heldInvoices);
        } catch (Throwable $e) {
            Log::error('POS Get Held Invoices Failed', [
                'store_id' => $this->storeId,
                'search' => $search,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            Notification::make()
                ->danger()
                ->title(__('pos.held_invoices_load_failed'))
                ->body($e->getMessage())
                ->send();

            return RpcResponse::error(message: $e->getMessage());
        }
    }

    /**
     * Fetch a held/draft invoice and format it for Alpine.js cart rehydration.
     *
     * ### Transaction Boundary: None (Read-Only)
     * - **Manages Transaction:** No. Read query delegated to `PosCheckoutService::getDraftInvoiceForRehydration()`.
     */
    public function fetchDraftInvoice(int $invoiceId): array
    {
        if (! $this->authorizeAction(['access_pos'], __('pos.draft_resume_failed'))) {
            return RpcResponse::error(message: __('pos.unauthorized_action'));
        }

        try {
            if (! $this->storeId) {
                $message = __('pos.select_store_first');
                Notification::make()
                    ->danger()
                    ->title($message)
                    ->send();

                return RpcResponse::error($message);
            }

            $draftData = PosCheckoutService::make()->getDraftInvoiceForRehydration($invoiceId, $this->storeId);

            return RpcResponse::success(data: $draftData);
        } catch (BusinessLogicException $e) {
            Notification::make()
                ->danger()
                ->title(__('pos.draft_resume_failed'))
                ->body($e->getMessage())
                ->send();

            return RpcResponse::error(message: $e->getMessage());
        } catch (Throwable $e) {
            Log::error('POS Fetch Draft Invoice Failed', [
                'invoice_id' => $invoiceId,
                'store_id' => $this->storeId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            Notification::make()
                ->danger()
                ->title(__('pos.draft_resume_failed'))
                ->body($e->getMessage())
                ->send();

            return RpcResponse::error(message: $e->getMessage());
        }
    }

    /**
     * Discard (delete) a held/draft invoice from the database via RPC.
     *
     * ### Transaction Boundary: Delegated (Boundary: `delegated`)
     * - **Manages Transaction:** Delegated to `PosCheckoutService::discardDraftInvoice()`.
     * - **State Sync:** Refreshes `$this->heldCartsCount` only after successful database deletion.
     * - **Return:** Standardized RpcResponse envelope.
     *
     * @return array<string, mixed>
     */
    public function discardDraftInvoice(int $invoiceId): array
    {
        if (! $this->authorizeAction(['delete_sale_invoice'], __('pos.draft_discard_failed'))) {
            return RpcResponse::error(message: __('pos.unauthorized_action'));
        }

        try {
            if (! $this->storeId) {
                $message = __('pos.select_store_first');
                Notification::make()
                    ->danger()
                    ->title($message)
                    ->send();

                return RpcResponse::error($message);
            }

            PosCheckoutService::make()->discardDraftInvoice($invoiceId, $this->storeId);
            $this->heldCartsCount = SaleInvoice::query()->filterByStore($this->storeId)->draft()->count();

            Notification::make()
                ->title(__('pos.held_cart_discarded'))
                ->success()
                ->send();

            return RpcResponse::success(data: ['invoice_id' => $invoiceId]);
        } catch (Throwable $e) {
            Log::error('POS Discard Draft Invoice Failed', [
                'invoice_id' => $invoiceId,
                'store_id' => $this->storeId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            Notification::make()
                ->danger()
                ->title(__('pos.draft_discard_failed'))
                ->body($e->getMessage())
                ->send();

            return RpcResponse::error(message: $e->getMessage());
        }
    }

    /**
     * Fetch localized display names and UOM labels for a list of cart variant IDs.
     *
     * ### Transaction Boundary: None (Read-Only)
     * - **Manages Transaction:** No. Read-only lookup scoped to the active store.
     *
     * @param  array<int, int|string>  $variantIds
     * @return array<string, mixed>
     */
    public function getLocalizedCartLabels(array $variantIds): array
    {
        if (! static::canAccess()) {
            return RpcResponse::error(message: __('pos.unauthorized_action'));
        }

        if (! $this->storeId) {
            return RpcResponse::error(message: __('pos.select_store_first'));
        }

        $cleanIds = array_values(array_unique(array_filter(
            array_map('intval', $variantIds),
            fn (int $id): bool => $id > 0
        )));

        if ($cleanIds === []) {
            return RpcResponse::success(data: ['variants' => []]);
        }

        try {
            $variants = ProductVariant::query()
                ->filterByStore((int) $this->storeId)
                ->whereIn('id', $cleanIds)
                ->with(['product', 'unitOfMeasure'])
                ->get()
                ->mapWithKeys(fn (ProductVariant $variant): array => [
                    $variant->id => [
                        'name' => $variant->full_qualified_name,
                        'uom_name' => $variant->unitOfMeasure?->name ?? '',
                        'allow_decimals' => (bool) ($variant->unitOfMeasure?->allow_decimals ?? false),
                        'allowed_decimals' => $variant->unitOfMeasure?->getEffectiveAllowedDecimals() ?? 0,
                        'is_active' => $variant->isFullyActive(),
                    ],
                ])
                ->all();

            return RpcResponse::success(data: ['variants' => $variants]);
        } catch (Throwable $e) {
            Log::error('POS Get Localized Cart Labels Failed', [
                'store_id' => $this->storeId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return RpcResponse::error(message: $e->getMessage());
        }
    }

    /**
     * Open a new cash shift for the current user in the active store via RPC.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function openCashShift(array $data): array
    {
        if (! $this->authorizeAction(['manage_own_cash_shift'], __('cash_shift.open_shift_failed'), sendNotification: false)) {
            return RpcResponse::error(message: __('pos.unauthorized_action'));
        }

        if (! $this->storeId) {
            return RpcResponse::error(message: __('pos.select_store_first'));
        }

        $validator = validator($data, [
            'opening_float' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999.99'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($validator->fails()) {
            return RpcResponse::fromValidator($validator);
        }

        $validated = $this->sanitizeValidatedInput($validator->validated());

        try {
            CashShiftService::make()->openShift(
                storeId: (int) $this->storeId,
                userId: (int) $this->user->id,
                openingFloat: (float) $validated['opening_float'],
                notes: $validated['notes'] ?? null,
            );

            $this->refreshActiveShiftState();

            Notification::make()
                ->success()
                ->title(__('cash_shift.shift_opened_success'))
                ->send();

            return RpcResponse::success(data: [
                'shift' => $this->activeShift,
                'movements' => $this->activeShiftMovements,
            ]);
        } catch (BusinessLogicException $e) {
            $this->refreshActiveShiftState();

            Log::warning('POS Open Cash Shift Conflict', [
                'company_id' => $this->user->company_id,
                'store_id' => $this->storeId,
                'user_id' => $this->user->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return RpcResponse::error(message: $e->getMessage());
        } catch (Throwable $e) {
            $this->logUnexpectedException('POS Open Cash Shift Failed', $e);

            return RpcResponse::error(message: __('pos.unexpected_error'));
        }
    }

    /**
     * Record a manual cash drawer movement inside the current open shift via RPC.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function recordCashMovement(array $data): array
    {
        if (! $this->authorizeAction(['manage_own_cash_shift'], __('cash_shift.record_movement_failed'), sendNotification: false)) {
            return RpcResponse::error(message: __('pos.unauthorized_action'));
        }

        if (! $this->storeId) {
            return RpcResponse::error(message: __('pos.select_store_first'));
        }

        $validator = validator($data, [
            'type' => ['required', Rule::enum(CashMovementType::class)],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999.99'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        if ($validator->fails()) {
            return RpcResponse::fromValidator($validator);
        }

        $validated = $this->sanitizeValidatedInput($validator->validated());
        $shift = null;

        try {
            $shift = CashShiftService::make()->getActiveShift(
                storeId: (int) $this->storeId,
                userId: (int) $this->user->id,
            );

            if (! $shift) {
                $this->refreshActiveShiftState();

                Log::warning('POS Record Cash Movement Conflict', [
                    'company_id' => $this->user->company_id,
                    'store_id' => $this->storeId,
                    'user_id' => $this->user->id,
                    'movement_type' => $validated['type'] ?? null,
                    'message' => __('cash_shift.cannot_modify_closed_shift'),
                ]);

                return RpcResponse::error(message: __('cash_shift.cannot_modify_closed_shift'));
            }

            CashShiftService::make()->recordMovement(
                shift: $shift,
                userId: (int) $this->user->id,
                type: CashMovementType::from((string) $validated['type']),
                amount: (float) $validated['amount'],
                reason: (string) $validated['reason'],
            );

            $this->refreshActiveShiftState();

            Notification::make()
                ->success()
                ->title(__('cash_shift.movement_recorded_success'))
                ->send();

            return RpcResponse::success(data: [
                'movements' => $this->activeShiftMovements,
            ]);
        } catch (BusinessLogicException $e) {
            $this->refreshActiveShiftState();

            Log::warning('POS Record Cash Movement Conflict', [
                'company_id' => $this->user->company_id,
                'store_id' => $this->storeId,
                'user_id' => $this->user->id,
                'shift_id' => $shift?->id,
                'movement_type' => $validated['type'] ?? null,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return RpcResponse::error(message: $e->getMessage());
        } catch (Throwable $e) {
            $this->logUnexpectedException('POS Record Cash Movement Failed', $e, [
                'shift_id' => $shift?->id,
                'movement_type' => $validated['type'] ?? null,
            ]);

            return RpcResponse::error(message: __('pos.unexpected_error'));
        }
    }

    /**
     * Close the current user's open cash shift using blind physical cash count via RPC.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function closeCashShift(array $data): array
    {
        if (! $this->authorizeAction(['manage_own_cash_shift'], __('cash_shift.close_shift_failed'), sendNotification: false)) {
            return RpcResponse::error(message: __('pos.unauthorized_action'));
        }

        if (! $this->storeId) {
            return RpcResponse::error(message: __('pos.select_store_first'));
        }

        $validator = validator($data, [
            'actual_cash' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999.99'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($validator->fails()) {
            return RpcResponse::fromValidator($validator);
        }

        $validated = $this->sanitizeValidatedInput($validator->validated());
        $shift = null;

        try {
            $service = CashShiftService::make();

            $shift = $service->getActiveShift(
                storeId: (int) $this->storeId,
                userId: (int) $this->user->id,
            );

            if (! $shift) {
                $this->refreshActiveShiftState();

                Log::warning('POS Close Cash Shift Conflict', [
                    'company_id' => $this->user->company_id,
                    'store_id' => $this->storeId,
                    'user_id' => $this->user->id,
                    'message' => __('cash_shift.shift_already_closed'),
                ]);

                return RpcResponse::error(message: __('cash_shift.shift_already_closed'));
            }

            $closedShift = $service->closeShift(
                shift: $shift,
                closedByUserId: (int) $this->user->id,
                actualCash: (float) $validated['actual_cash'],
                notes: $validated['notes'] ?? null,
            );

            $this->refreshActiveShiftState();

            $showSummary = $this->canViewShiftSummary;
            $summary = $showSummary ? $service->getShiftBreakdown($closedShift) : null;

            Notification::make()
                ->success()
                ->title(__('cash_shift.shift_closed_success'))
                ->send();

            return RpcResponse::success(data: [
                'shift_id' => $closedShift->id,
                'show_summary' => $showSummary,
                'summary' => $summary,
            ]);
        } catch (BusinessLogicException $e) {
            $this->refreshActiveShiftState();

            Log::warning('POS Close Cash Shift Conflict', [
                'company_id' => $this->user->company_id,
                'store_id' => $this->storeId,
                'user_id' => $this->user->id,
                'shift_id' => $shift?->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return RpcResponse::error(message: $e->getMessage());
        } catch (Throwable $e) {
            $this->logUnexpectedException('POS Close Cash Shift Failed', $e, [
                'shift_id' => $shift?->id,
            ]);

            return RpcResponse::error(message: __('pos.unexpected_error'));
        }
    }

    /**
     * Look up a sale invoice by exact invoice number for starting a sale return from POS.
     *
     * @return array<string, mixed>
     */
    public function lookupReturnableInvoice(string $invoiceNumber): array
    {
        if (! $this->authorizeAction(['create_sale_return'], __('pos.return_lookup_failed'), sendNotification: false)) {
            return RpcResponse::error(message: __('pos.unauthorized_action'));
        }

        if (! $this->storeId) {
            return RpcResponse::error(message: __('pos.select_store_first'));
        }

        $trimmed = trim($invoiceNumber);

        $validator = validator(
            ['invoice_number' => $trimmed],
            ['invoice_number' => ['required', 'string', 'max:100']]
        );

        if ($validator->fails()) {
            return RpcResponse::fromValidator($validator);
        }

        try {
            $invoice = SaleInvoice::query()
                ->with(['customer:id,name', 'store:id,name_en,name_ar'])
                ->filterByStore((int) $this->storeId)
                ->where('invoice_number', $trimmed)
                ->first();

            if (! $invoice && $this->user->isCompanyLevel()) {
                $invoice = SaleInvoice::query()
                    ->with(['customer:id,name', 'store:id,name_en,name_ar'])
                    ->where('invoice_number', $trimmed)
                    ->first();
            }

            if (! $invoice) {
                return RpcResponse::error(
                    message: __('pos.return_invoice_not_found', ['number' => $trimmed])
                );
            }

            if ($invoice->isDraft()) {
                return RpcResponse::error(
                    message: __('pos.return_invoice_is_draft', ['number' => $invoice->invoice_number])
                );
            }

            if ($invoice->isFullyReturned()) {
                return RpcResponse::error(
                    message: __('pos.return_invoice_fully_returned', ['number' => $invoice->invoice_number])
                );
            }

            return RpcResponse::success(data: [
                'invoice' => $this->formatReturnableInvoicePayload($invoice),
            ]);
        } catch (Throwable $e) {
            $this->logUnexpectedException('POS Lookup Returnable Invoice Failed', $e, [
                'invoice_number' => $trimmed,
            ]);

            return RpcResponse::error(message: __('pos.unexpected_error'));
        }
    }

    /**
     * Retrieve the most recent finalized returnable sale invoices for the active store.
     *
     * @return array<string, mixed>
     */
    public function getRecentReturnableInvoices(): array
    {
        if (! $this->authorizeAction(['create_sale_return'], __('pos.return_lookup_failed'), sendNotification: false)) {
            return RpcResponse::error(message: __('pos.unauthorized_action'));
        }

        if (! $this->storeId) {
            return RpcResponse::error(message: __('pos.select_store_first'));
        }

        try {
            $invoices = SaleInvoice::query()
                ->filterByStore((int) $this->storeId)
                ->returnable()
                ->with(['customer:id,name', 'store:id,name_en,name_ar'])
                ->latest('finalized_at')
                ->limit(6)
                ->get()
                ->map(fn (SaleInvoice $invoice): array => $this->formatReturnableInvoicePayload($invoice))
                ->values()
                ->all();

            return RpcResponse::success(data: [
                'invoices' => $invoices,
            ]);
        } catch (Throwable $e) {
            $this->logUnexpectedException('POS Load Recent Returnable Invoices Failed', $e);

            return RpcResponse::error(message: __('pos.unexpected_error'));
        }
    }

    /**
     * Build the lightweight client preview payload for a returnable sale invoice.
     *
     * @return array<string, mixed>
     */
    private function formatReturnableInvoicePayload(SaleInvoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'customer_name' => $invoice->customer?->name ?? __('pos.walk_in'),
            'store_id' => $invoice->store_id,
            'store_name' => $invoice->store?->name ?? '',
            'is_different_store' => (int) $invoice->store_id !== (int) $this->storeId,
            'total_amount' => (float) $invoice->total_amount,
            'payment_method_label' => $invoice->payment_method?->getLabel() ?? '—',
            'return_status' => $invoice->return_status?->value,
            'return_status_label' => $invoice->return_status?->getLabel() ?? '',
            'is_partially_returned' => $invoice->isPartiallyReturned(),
            'finalized_at_formatted' => $invoice->finalized_at?->format('d-m-Y h:i A') ?? '',
            'return_url' => SaleReturnInvoiceResource::getUrl('create', ['original_invoice_id' => $invoice->id]),
        ];
    }

    /**
     * Dispatch a sound cue event to the browser sound engine.
     */
    private function dispatchSound(SoundType $sound): void
    {
        $sound->dispatch($this);
    }

    /**
     * Authorize a POS action against page access and all required Spatie permissions.
     *
     * @param  array<int, string>  $permissions
     */
    private function authorizeAction(
        array $permissions,
        ?string $title = null,
        bool $dispatchErrorSound = false,
        bool $sendNotification = true,
    ): bool {
        if (static::canAccess() && $this->hasAllPermissions($permissions)) {
            return true;
        }

        if ($sendNotification) {
            Notification::make()
                ->danger()
                ->title($title ?? __('pos.operation_failed'))
                ->body(__('pos.unauthorized_action'))
                ->send();
        }

        if ($dispatchErrorSound) {
            $this->dispatchSound(SoundType::Error);
        }

        return false;
    }

    /**
     * Trim validated string inputs and convert blank strings to null.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function sanitizeValidatedInput(array $validated): array
    {
        return array_map(
            fn (mixed $value): mixed => is_string($value) ? (blank($value) ? null : trim($value)) : $value,
            $validated
        );
    }

    /**
     * Log an unexpected exception with structured multi-tenant context and forward it to Laravel's reporter.
     *
     * @param  array<string, mixed>  $extra
     */
    private function logUnexpectedException(string $contextLabel, Throwable $e, array $extra = []): void
    {
        Log::error($contextLabel, array_merge([
            'company_id' => $this->user->company_id,
            'store_id' => $this->storeId,
            'user_id' => $this->user->id,
            'exception' => $e::class,
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ], $extra));

        report($e);
    }

    /**
     * Verify the authenticated user holds every permission in the list.
     *
     * @param  array<int, string>  $permissions
     */
    private function hasAllPermissions(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if (! $this->user->can($permission)) {
                return false;
            }
        }

        return true;
    }

    private function selectedStoreSessionKey(): string
    {
        return $this->user->posActiveStoreSessionKey();
    }

    private function resolvePersistedStoreId(): ?int
    {
        if (! $this->user->isCompanyLevel()) {
            return null;
        }

        $sessionKey = $this->selectedStoreSessionKey();
        $candidateStoreId = (int) session($sessionKey, 0);

        if ($candidateStoreId <= 0) {
            return null;
        }

        if (! Store::query()->where('id', $candidateStoreId)->exists()) {
            session()->forget($sessionKey);

            return null;
        }

        return $candidateStoreId;
    }

    /**
     * Populates all public reference-data properties from the database.
     * Called on mount() and after any action that changes the active store.
     */
    private function refreshStoreContext(?int $newStoreId = null): void
    {
        $this->resetPage();

        if ($this->user->isStoreLevel()) {
            $this->storeId = $this->user->store_id;
        } elseif ($this->user->isCompanyLevel() && $newStoreId !== null) {
            $this->storeId = $newStoreId;
        }

        $this->currencySymbol = $this->user->company->currency_symbol ?? '$';

        $storesCollection = $this->stores();
        $this->storeList = $storesCollection->toArray();

        $activeStore = $this->storeId ? $storesCollection->firstWhere('id', $this->storeId) : null;
        $this->storeName = $activeStore ? $activeStore['name'] : __('pos.select_store');
        $this->requireOpenShift = (bool) ($activeStore['pos_require_open_shift'] ?? false);
        $this->backOfficeRequireOpenShift = (bool) ($activeStore['back_office_require_open_shift'] ?? false);

        $this->heldCartsCount = $this->storeId
            ? SaleInvoice::query()->filterByStore($this->storeId)->draft()->count()
            : 0;

        $this->refreshActiveShiftState();

        $this->categoryList = $this->productCategories()->toArray();
        $this->customerList = $this->customers()->toArray();
        $this->shippingDestinationList = $this->shippingDestinations()->toArray();
        $this->paymentMethodList = $this->paymentMethodList()->toArray();
    }

    /**
     * Synchronize active open shift and recent movement history for the current store and cashier.
     */
    private function refreshActiveShiftState(): void
    {
        if (! $this->storeId || ! Auth::check()) {
            $this->requireOpenShift = false;
            $this->backOfficeRequireOpenShift = false;
            $this->activeShift = null;
            $this->activeShiftMovements = [];

            return;
        }

        $storeSettings = Store::query()
            ->whereKey($this->storeId)
            ->first(['pos_require_open_shift', 'back_office_require_open_shift']);

        $this->requireOpenShift = (bool) ($storeSettings?->pos_require_open_shift ?? false);
        $this->backOfficeRequireOpenShift = (bool) ($storeSettings?->back_office_require_open_shift ?? false);

        /** @var CashShift|null $shift */
        $shift = CashShiftService::make()->getActiveShift(
            storeId: (int) $this->storeId,
            userId: (int) $this->user->id,
        );

        if (! $shift) {
            $this->activeShift = null;
            $this->activeShiftMovements = [];

            return;
        }

        $this->activeShift = [
            'id' => $shift->id,
            'opening_float' => (float) $shift->opening_float,
            'opened_at_time' => $shift->opened_at?->format('h:i A') ?? '',
            'opened_at_formatted' => $shift->opened_at?->format('d-m-Y h:i A') ?? '',
            'opened_at_human' => $shift->opened_at?->diffForHumans() ?? '',
            'notes' => $shift->notes,
        ];

        $this->activeShiftMovements = $shift->movements()
            ->with(['user:id,name'])
            ->latest('id')
            ->get()
            ->map(fn ($movement): array => [
                'id' => $movement->id,
                'type' => $movement->type->value,
                'type_label' => $movement->type->getLabel(),
                'direction' => $movement->type->direction(),
                'is_inflow' => $movement->type->isInflow(),
                'amount' => (float) $movement->amount,
                'reason' => $movement->reason,
                'user_name' => $movement->user?->name ?? __('app.unknown'),
                'created_at_formatted' => $movement->created_at?->format('d-m-Y h:i A') ?? '',
            ])
            ->values()
            ->all();
    }

    /**
     * Fetch Categories
     */
    private function productCategories(): Collection|BaseCollection
    {
        if (! $this->storeId) {
            return collect();
        }

        return ProductCategory::query()
            ->active()
            ->filterByStore($this->storeId)
            ->get(['id', 'name_en', 'name_ar'])
            ->map(fn ($cat) => [
                'id' => $cat->id,
                'name' => $cat->name,
            ]);
    }

    /**
     * Fetch Shipping Destinations for active store
     */
    private function shippingDestinations(): BaseCollection
    {
        if (! $this->storeId) {
            return collect();
        }

        return ShippingDestination::query()
            ->active()
            ->where('store_id', $this->storeId)
            ->get(['id', 'name', 'cost']);
    }

    private function customers(): BaseCollection
    {
        return Customer::query()
            ->active()
            ->get(['id', 'name', 'phone']);
    }

    private function stores(): Collection|BaseCollection
    {
        $storesQuery = Store::query();
        if ($this->user->isStoreLevel()) {
            $storesQuery->where('id', $this->user->store_id);
        }

        return $storesQuery->get(['id', 'name_en', 'name_ar', 'pos_require_open_shift', 'back_office_require_open_shift'])
            ->map(fn ($s) => [
                'id' => $s->id,
                'name' => $s->name,
                'pos_require_open_shift' => (bool) $s->pos_require_open_shift,
                'back_office_require_open_shift' => (bool) $s->back_office_require_open_shift,
            ]);
    }

    private function paginatedVariants()
    {
        // Fetch Products (Variants) with Server-Side Pagination
        $isSearching = filled($this->search);

        $variantsQuery = ProductVariant::query()
            ->with(['product', 'barcodes', 'unitOfMeasure']);

        // Keep default catalog browsing clean (active only), but surface inactive
        // variants/products when actively searching so cashiers see an Inactive card
        // instead of an unexplained empty result.
        if (! $isSearching) {
            $variantsQuery->active()
                ->whereHas('product', fn ($q) => $q->active());
        }

        // Force empty results if no store is selected (Company Level admin hasn't picked yet)
        $variantsQuery->filterByStore($this->storeId ?? 0);

        if ($this->categoryId) {
            $variantsQuery->filterByCategory($this->categoryId);
        }

        if ($isSearching) {
            $variantsQuery->fullNameSearch(trim($this->search));
        }

        return $variantsQuery->paginate($this->perPage ?? 10);
    }

    private function paymentMethodList(): BaseCollection
    {
        return collect(PaymentMethod::cases())->map(fn ($pm) => [
            'value' => $pm->value,
            'label' => $pm->getLabel(),
        ]);
    }
}
