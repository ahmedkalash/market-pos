<?php

namespace App\Filament\Concerns\PosTerminal;

use App\DTOs\Checkout\CartItemDTO;
use App\DTOs\Checkout\CheckoutMetaDataDTO;
use App\Exceptions\BusinessLogicException;
use App\Filament\Pages\PosTerminal;
use App\Models\InvoiceExtraItemPreset;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Services\PosCheckoutService;
use App\Support\RpcResponse;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Throwable;

/** @mixin PosTerminal */
trait HandlesPosCheckoutAndDrafts
{
    #[Locked]
    public int $heldCartsCount = 0;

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

        $this->runPosAction(
            logLabel: 'POS Checkout',
            failureTitle: __('pos.checkout_failed'),
            callback: function () use ($cartData, $metaData): void {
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
            },
            permissions: [$draftPermission, 'finalize_sale_invoice'],
            context: [
                'draft_invoice_id' => $metaData['draft_invoice_id'] ?? null,
                'payment_method' => $metaData['payment_method'] ?? null,
                'cart_count' => count($cartData),
            ],
            onBusinessLogicException: fn () => $this->refreshActiveShiftState(),
        );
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
        $isUpdatingDraft = filled($metaData['draft_invoice_id'] ?? null);
        $draftPermission = $isUpdatingDraft
            ? 'update_sale_invoice'
            : 'create_sale_invoice';

        $this->runPosAction(
            logLabel: 'POS Hold Cart',
            failureTitle: __('pos.cart_hold_failed'),
            callback: function () use ($cartData, $metaData, $isUpdatingDraft): void {
                $metaData['store_id'] = (int) $this->storeId;
                $metaData['company_id'] = (int) $this->user->company_id;

                $this->validateCheckoutPayload($cartData, $metaData);

                $cartItems = array_map(fn (array $item): CartItemDTO => CartItemDTO::fromArray($item), $cartData);
                $metaDto = CheckoutMetaDataDTO::fromArray($metaData);

                $invoice = PosCheckoutService::make()->holdCart($cartItems, $metaDto, $this->user->id);

                Notification::make()
                    ->success()
                    ->title(__('pos.cart_held_success'))
                    ->body(__($isUpdatingDraft ? 'pos.draft_invoice_updated' : 'pos.draft_invoice_created', ['number' => $invoice->invoice_number]))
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
            },
            permissions: [$draftPermission],
            context: [
                'draft_invoice_id' => $metaData['draft_invoice_id'] ?? null,
                'cart_count' => count($cartData),
            ],
        );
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
        $isUpdatingDraft = filled($metaData['draft_invoice_id'] ?? null);
        $draftPermission = $isUpdatingDraft
            ? 'update_sale_invoice'
            : 'create_sale_invoice';

        if (! $this->authorizeAction([$draftPermission], __('pos.cart_hold_failed'))) {
            return RpcResponse::error(message: __('pos.unauthorized_action'));
        }

        if (($storeError = $this->resolveInactiveStoreError()) !== null) {
            Notification::make()
                ->danger()
                ->title($storeError)
                ->send();

            return RpcResponse::error(message: $storeError);
        }

        // Step 1: Hold the active cart
        try {
            $metaData['store_id'] = (int) $this->storeId;
            $metaData['company_id'] = (int) $this->user->company_id;

            $this->validateCheckoutPayload($cartData, $metaData);

            $cartItems = array_map(fn (array $item): CartItemDTO => CartItemDTO::fromArray($item), $cartData);
            $metaDto = CheckoutMetaDataDTO::fromArray($metaData);

            $heldInvoice = PosCheckoutService::make()->holdCart($cartItems, $metaDto, $this->user->id);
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
            ->body(__($isUpdatingDraft ? 'pos.draft_invoice_updated' : 'pos.draft_invoice_created', ['number' => $heldInvoice->invoice_number]))
            ->send();

        $this->heldCartsCount = SaleInvoice::query()->filterByStore($this->storeId)->draft()->count();

        // Step 2: Fetch the target draft; keep held_invoice_id in error data so Alpine clears the held cart.
        try {
            $draftData = PosCheckoutService::make()->getDraftInvoiceForRehydration($resumeDraftId, (int) $this->storeId);
            $this->notifyIfDraftHasMissingItems($draftData);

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
     * Retrieve active extra item presets for the current store.
     *
     * ### Transaction Boundary: None (Read-Only)
     * - **Manages Transaction:** No. Read-only database query.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getExtraItemPresets(): array
    {
        if (! static::canAccess() || ! $this->hasActiveStore(sendNotification: false)) {
            return [];
        }

        try {
            return InvoiceExtraItemPreset::query()
                ->forSaleInvoice()
                ->effectivelyActive()
                ->filterByStore($this->storeId)
                ->get(['id', 'name', 'action_type', 'amount', 'notes'])
                ->toArray();
        } catch (Throwable $e) {
            $this->logUnexpectedException('POS Get Extra Item Presets Failed', $e);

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
        return $this->runPosRpc(
            logLabel: 'POS Get Held Invoices',
            permissions: ['access_pos'],
            callback: function () use ($search): array {
                $heldInvoices = PosCheckoutService::make()->getHeldInvoices($this->storeId, $search);

                if (blank($search)) {
                    $this->heldCartsCount = SaleInvoice::query()->filterByStore($this->storeId)->draft()->count();
                }

                return RpcResponse::success(data: $heldInvoices);
            },
            failureTitle: __('pos.held_invoices_load_failed'),
            notifyOnError: true,
            context: ['search' => $search],
        );
    }

    /**
     * Fetch a held/draft invoice and format it for Alpine.js cart rehydration.
     *
     * ### Transaction Boundary: None (Read-Only)
     * - **Manages Transaction:** No. Read query delegated to `PosCheckoutService::getDraftInvoiceForRehydration()`.
     */
    public function fetchDraftInvoice(int $invoiceId): array
    {
        return $this->runPosRpc(
            logLabel: 'POS Fetch Draft Invoice',
            permissions: ['access_pos'],
            callback: function () use ($invoiceId): array {
                $draftData = PosCheckoutService::make()->getDraftInvoiceForRehydration($invoiceId, $this->storeId);
                $this->notifyIfDraftHasMissingItems($draftData);

                return RpcResponse::success(data: $draftData);
            },
            failureTitle: __('pos.draft_resume_failed'),
            notifyOnError: true,
            context: ['invoice_id' => $invoiceId],
        );
    }

    /**
     * Warn the cashier when resumed draft lines reference variants that no longer exist.
     *
     * @param  array<string, mixed>  $draftData
     */
    private function notifyIfDraftHasMissingItems(array $draftData): void
    {
        $missingCount = (int) ($draftData['missing_items_count'] ?? 0);
        if ($missingCount <= 0) {
            return;
        }

        Notification::make()
            ->warning()
            ->title(__('pos.draft_missing_items_title'))
            ->body(__('pos.draft_missing_items_warning', ['count' => $missingCount]))
            ->send();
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
        return $this->runPosRpc(
            logLabel: 'POS Discard Draft Invoice',
            permissions: ['delete_sale_invoice'],
            callback: function () use ($invoiceId): array {
                PosCheckoutService::make()->discardDraftInvoice($invoiceId, $this->storeId);
                $this->heldCartsCount = SaleInvoice::query()->filterByStore($this->storeId)->draft()->count();

                Notification::make()
                    ->title(__('pos.held_cart_discarded'))
                    ->success()
                    ->send();

                return RpcResponse::success(data: ['invoice_id' => $invoiceId]);
            },
            failureTitle: __('pos.draft_discard_failed'),
            notifyOnError: true,
            context: ['invoice_id' => $invoiceId],
        );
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
        return $this->runPosRpc(
            logLabel: 'POS Get Localized Cart Labels',
            permissions: ['access_pos'],
            callback: function () use ($variantIds): array {
                $cleanIds = array_values(array_unique(array_filter(
                    array_map('intval', $variantIds),
                    fn (int $id): bool => $id > 0
                )));

                if ($cleanIds === []) {
                    return RpcResponse::success(data: ['variants' => []]);
                }

                $variants = ProductVariant::query()
                    ->filterByStore((int) $this->storeId)
                    ->whereIn('id', $cleanIds)
                    ->with(['product', 'store', 'unitOfMeasure'])
                    ->get()
                    ->mapWithKeys(fn (ProductVariant $variant): array => [
                        $variant->id => [
                            'name' => $variant->full_qualified_name,
                            'uom_name' => $variant->unitOfMeasure?->name ?? '',
                            'allow_decimals' => (bool) ($variant->unitOfMeasure?->allow_decimals ?? false),
                            'allowed_decimals' => $variant->unitOfMeasure?->getEffectiveAllowedDecimals() ?? 0,
                            'is_active' => $variant->isEffectivelyActive(),
                        ],
                    ])
                    ->all();

                return RpcResponse::success(data: ['variants' => $variants]);
            },
        );
    }
}
