<?php

namespace App\Services;

use App\DTOs\Checkout\CartItemDTO;
use App\DTOs\Checkout\CheckoutMetaDataDTO;
use App\DTOs\Pos\PosProductVariantDTO;
use App\Enums\PriceType;
use App\Enums\SaleChannel;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SequenceType;
use App\Exceptions\BusinessLogicException;
use App\Exceptions\DraftInvoiceUnavailableException;
use App\Models\Customer;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceExtraItem;
use App\Models\SaleInvoiceItem;
use App\Models\ShippingDestination;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Coordinates the full checkout and holding lifecycles for the POS Terminal.
 *
 * Serves as the primary transaction orchestrator for cashier operations,
 * creating draft sales documents and delegating financial recalculations
 * and inventory movements to SaleInvoiceService.
 */
class PosCheckoutService
{
    public static function make(): static
    {
        return app(static::class);
    }

    /**
     * Finalize POS checkout: atomically create invoice, calculate totals, deduct stock, and lock as Finalized.
     *
     * ### Transaction Boundary: Self-Contained (Boundary: `self`)
     * - **Manages Transaction:** Yes (`DB::transaction`). Callers do not need to wrap this in a transaction.
     * - **Nesting:** If invoked within an outer transaction, it seamlessly participates in that transaction.
     * - **Rollback:** Any validation failure (e.g. stock deficit, wholesale threshold, discount violation)
     *   triggers an immediate rollback, leaving zero uncommitted or orphan records in the database.
     * - **Orchestration:** Atomically wraps:
     *   1. `CashShiftService::resolveActiveShiftForCheckout()` (locks & validates open shift requirement)
     *   2. `saveDraftInvoice()` (draft invoice header, lines, and extra items)
     *   3. `SaleInvoiceService::recalculateTotals()` (prices, discounts, line totals)
     *   4. `SaleInvoiceService::finalize()` (inventory stock deduction & finalized status)
     *
     * @param  array<CartItemDTO>|array<array<string, mixed>>  $cartData
     * @param  CheckoutMetaDataDTO|array<string, mixed>  $metaData
     * @return SaleInvoice The freshly reloaded, finalized SaleInvoice.
     *
     * @throws ValidationException If items are missing or available stock is insufficient.
     * @throws BusinessLogicException If wholesale threshold or discount rules are violated.
     * @throws Throwable
     */
    public function checkout(array $cartData, CheckoutMetaDataDTO | array $metaData, int $userId): SaleInvoice
    {
        $cartItems = array_map(
            fn ($item): CartItemDTO => $item instanceof CartItemDTO ? $item : CartItemDTO::fromArray($item),
            $cartData
        );
        $meta = $metaData instanceof CheckoutMetaDataDTO ? $metaData : CheckoutMetaDataDTO::fromArray($metaData);

        return DB::transaction(function () use ($cartItems, $meta, $userId) {
            $activeShift = CashShiftService::make()->resolveActiveShiftForCheckout(
                storeId: $meta->storeId,
                userId: $userId,
                channel: SaleChannel::Pos,
            );

            $invoice = $this->saveDraftInvoice($cartItems, $meta, $userId, $meta->draftInvoiceId, $activeShift?->id);

            SaleInvoiceService::make()->recalculateTotals($invoice);
            SaleInvoiceService::make()->finalize($invoice, SaleChannel::Pos, $userId);

            return $invoice->fresh();
        }, 3);
    }

    /**
     * Put an active POS cart on hold by creating or updating a draft sale invoice without deducting stock.
     *
     * ### Transaction Boundary: Self-Contained (Boundary: `self`)
     * - **Manages Transaction:** Yes (`DB::transaction`).
     * - **Rollback:** Any calculation or line item failure automatically rolls back the entire draft creation.
     * - **Stock Impact:** None. Unlike checkout, stock is NOT deducted; invoice remains in Draft status.
     *
     * @param  array<CartItemDTO>|array<array<string, mixed>>  $cartData
     * @param  CheckoutMetaDataDTO|array<string, mixed>  $metaData
     * @return SaleInvoice The freshly reloaded draft SaleInvoice.
     *
     * @throws ValidationException If items are missing or cart data is invalid.
     * @throws BusinessLogicException If line calculations breach business rules.
     * @throws Throwable
     */
    public function holdCart(array $cartData, CheckoutMetaDataDTO | array $metaData, int $userId): SaleInvoice
    {
        $cartItems = array_map(
            fn ($item): CartItemDTO => $item instanceof CartItemDTO ? $item : CartItemDTO::fromArray($item),
            $cartData
        );
        $meta = $metaData instanceof CheckoutMetaDataDTO ? $metaData : CheckoutMetaDataDTO::fromArray($metaData);

        return DB::transaction(function () use ($cartItems, $meta, $userId) {
            SafeDeletionService::make()->assertStoreIsActive($meta->storeId);

            $invoice = $this->saveDraftInvoice($cartItems, $meta, $userId, $meta->draftInvoiceId, lockVariants: false);

            SaleInvoiceService::make()->recalculateTotals($invoice);

            return $invoice->fresh();
        });
    }

    /**
     * Create or update a draft sale invoice header along with its line items and extra charges.
     *
     * ### Transaction Boundary: Required Outer Transaction (Boundary: `required`)
     * - **Manages Transaction:** No. This is an internal helper that MUST execute inside an active
     *   database transaction (provided by `checkout()` or `holdCart()`).
     * - **Concurrency:** Locks variants in ascending ID order when `$lockVariants` is true (`checkout()`),
     *   and skips row locks on `holdCart()` since holding does not deduct stock.
     *
     * @param  array<CartItemDTO>  $cartItems
     * @return SaleInvoice The draft invoice.
     *
     * @throws ValidationException|DraftInvoiceUnavailableException
     */
    private function saveDraftInvoice(
        array $cartItems,
        CheckoutMetaDataDTO $metaData,
        int $userId,
        ?int $draftInvoiceId = null,
        ?int $cashShiftId = null,
        bool $lockVariants = true,
    ): SaleInvoice {
        $seenVariantIds = [];
        foreach ($cartItems as $item) {
            if (isset($seenVariantIds[$item->variantId])) {
                throw ValidationException::withMessages([
                    'cart' => __('sale_invoice.duplicate_barcode'),
                ]);
            }

            $seenVariantIds[$item->variantId] = true;
        }

        $storeId = $metaData->storeId;
        $companyId = $metaData->companyId;

        $this->assertActiveCustomerAndShippingDestination($metaData);

        if ($draftInvoiceId) {
            /** @var SaleInvoice|null $invoice */
            $invoice = SaleInvoice::where('id', $draftInvoiceId)
                ->filterByCompany($companyId)
                ->filterByStore($storeId)
                ->lockForUpdate()
                ->first();

            if (! $invoice) {
                throw DraftInvoiceUnavailableException::notFound();
            }

            if (! $invoice->isDraft()) {
                throw DraftInvoiceUnavailableException::alreadySettled();
            }

            $invoice->update([
                'cash_shift_id' => $cashShiftId,
                'customer_id' => $metaData->customerId,
                'hold_reference' => $metaData->holdReference,
                'payment_method' => $metaData->paymentMethod,
                'discount_type' => $metaData->globalDiscountType,
                'discount_amount' => $metaData->globalDiscountAmount,
                'shipping_destination_id' => $metaData->shippingDestinationId,
                'shipping_cost' => $metaData->shippingCost ?? 0.0,
                'shipping_address' => $metaData->shippingAddress,
            ]);

            $invoice->items()->delete();
            $invoice->extraItems()->delete();
        } else {
            $invoice = SaleInvoice::create([
                'company_id' => $companyId,
                'store_id' => $storeId, // Ensures POS sales are linked to the cashier's store
                'cash_shift_id' => $cashShiftId,
                'customer_id' => $metaData->customerId,
                'invoice_number' => SequenceService::make()->next($companyId, SequenceType::SaleInvoice),
                'hold_reference' => $metaData->holdReference,
                'status' => SaleInvoiceStatus::Draft,
                'payment_method' => $metaData->paymentMethod,
                'discount_type' => $metaData->globalDiscountType,
                'discount_amount' => $metaData->globalDiscountAmount,
                'shipping_destination_id' => $metaData->shippingDestinationId,
                'shipping_cost' => $metaData->shippingCost ?? 0.0,
                'shipping_address' => $metaData->shippingAddress,
                'created_by' => $userId,
                'notes' => __('pos.created_via_terminal'),
            ]);
        }

        $variantIds = array_keys($seenVariantIds);
        $variants = ProductVariant::whereIn('id', $variantIds)
            ->with(['product', 'store'])
            ->filterByStore($storeId)
            ->orderBy('id')
            ->when($lockVariants, static fn ($query) => $query->lockForUpdate())
            ->get()
            ->keyBy('id');

        foreach ($cartItems as $item) {
            /** @var ProductVariant|null $variant */
            $variant = $variants->get($item->variantId);
            if (! $variant) {
                throw ValidationException::withMessages([
                    'cart' => __('sale_invoice.product_not_found'),
                ]);
            }

            if (! $variant->isEffectivelyActive()) {
                throw ValidationException::withMessages([
                    'cart' => __('pos.barcode_product_inactive', [
                        'name' => $variant->full_qualified_name,
                    ]),
                ]);
            }

            $quantity = $item->quantity;
            $priceType = $item->priceType;

            if ($priceType === PriceType::Wholesale && ! $variant->wholesale_enabled) {
                throw ValidationException::withMessages([
                    'cart' => __('sale_invoice.wholesale_not_enabled', [
                        'item' => $variant->full_qualified_name,
                    ]),
                ]);
            }

            if (round($quantity, 3) > round((float) $variant->quantity, 3)) {
                throw ValidationException::withMessages([
                    'cart' => __('pos.insufficient_stock_error', [
                        'product' => $variant->full_qualified_name,
                        'available' => (float) $variant->quantity,
                    ]),
                ]);
            }

            SaleInvoiceItem::create([
                'sale_invoice_id' => $invoice->id,
                'product_variant_id' => $variant->id,
                'price_type' => $priceType,
                'unit_price' => $item->unitPrice, // Gets overwritten securely by recalculateTotals
                'quantity' => $quantity,
                'discount_type' => $item->discountType,
                'unit_discount_amount' => $item->discountAmount,
                'subtotal' => 0, // Recalculated securely
                'tax_rate' => 0,
                'tax_amount' => 0,
                'line_total' => 0,
            ]);
        }

        foreach ($metaData->extraItems as $extraItem) {
            SaleInvoiceExtraItem::create([
                'sale_invoice_id' => $invoice->id,
                'name' => $extraItem->name,
                'action_type' => $extraItem->actionType,
                'amount' => $extraItem->amount,
                'notes' => $extraItem->notes,
            ]);
        }

        return $invoice;
    }

    /**
     * Ensure any supplied customer and shipping destination belong to this tenant/store and remain active.
     *
     * Enforced inside the service layer (in addition to `PosTerminal`'s `Validation` trait) so every
     * caller — Livewire POS, future APIs, jobs, and service-level tests — upholds the same invariant.
     *
     * @throws ValidationException When the referenced customer or shipping destination is inactive or invalid.
     */
    private function assertActiveCustomerAndShippingDestination(CheckoutMetaDataDTO $metaData): void
    {
        if ($metaData->customerId !== null) {
            $customerIsActive = Customer::query()
                ->where('company_id', $metaData->companyId)
                ->whereKey($metaData->customerId)
                ->active()
                ->exists();

            if (! $customerIsActive) {
                throw ValidationException::withMessages([
                    'meta.customer_id' => __('pos.customer_inactive'),
                ]);
            }
        }

        if ($metaData->shippingDestinationId !== null) {
            $destinationIsActive = ShippingDestination::query()
                ->where('company_id', $metaData->companyId)
                ->filterByStore($metaData->storeId)
                ->whereKey($metaData->shippingDestinationId)
                ->effectivelyActive()
                ->exists();

            if (! $destinationIsActive) {
                throw ValidationException::withMessages([
                    'meta.shipping_destination_id' => __('pos.shipping_destination_inactive'),
                ]);
            }
        }
    }

    private function escapeLikeWildcards(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }

    /**
     * Retrieve held/draft invoices for a given store, optionally filtered by search query.
     *
     * ### Transaction Boundary: None (Read-Only)
     * - **Manages Transaction:** No. This is a read-only query method.
     * - **Side Effects:** None. Performs zero database writes.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getHeldInvoices(int $storeId, ?string $search = null, int $limit = 50): array
    {
        $query = SaleInvoice::query()
            ->filterByStore($storeId)
            ->draft();

        if (filled($search)) {
            $like = '%'.$this->escapeLikeWildcards(trim($search)).'%';
            $query->where(function ($q) use ($like) {
                $q->where('hold_reference', 'like', $like)
                    ->orWhere('invoice_number', 'like', $like)
                    ->orWhereHas('customer', function ($cq) use ($like) {
                        $cq->where('name', 'like', $like)
                            ->orWhere('phone', 'like', $like);
                    })
                    ->orWhereHas('items.variant', function ($vq) use ($like) {
                        $vq->where('name_en', 'like', $like)
                            ->orWhere('name_ar', 'like', $like)
                            ->orWhereHas('product', function ($pq) use ($like) {
                                $pq->where('name_en', 'like', $like)
                                    ->orWhere('name_ar', 'like', $like);
                            });
                    });
            });
        }

        return $query
            ->with([
                'customer:id,name,phone',
                'createdBy:id,name',
                'items.variant.product:id,name_en,name_ar',
            ])
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(function (SaleInvoice $invoice) {
                $itemsCount = $invoice->items->sum('quantity');
                $itemsPreview = $invoice->items
                    ->take(3)
                    ->map(fn ($item) => ($item->variant?->name ?: $item->variant?->full_qualified_name ?: __('app.unknown_product')).' (x'.(float) $item->quantity.')')
                    ->implode(', ');

                if ($invoice->items->count() > 3) {
                    $itemsPreview .= ', +'.($invoice->items->count() - 3).' '.__('pos.more_items');
                }

                return [
                    'id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'hold_reference' => $invoice->hold_reference ?: null,
                    'customer_id' => $invoice->customer_id,
                    'customer_name' => $invoice->customer?->name ?? __('pos.walk_in'),
                    'customer_phone' => $invoice->customer?->phone,
                    'items_count' => (float) $itemsCount,
                    'items_preview' => $itemsPreview,
                    'total_amount' => (float) $invoice->total_amount,
                    'created_at_human' => $invoice->created_at?->diffForHumans() ?? '',
                    'created_at_formatted' => $invoice->created_at?->format('H:i - d/m/Y') ?? '',
                    'cashier_name' => $invoice->createdBy?->name ?? __('app.unknown'),
                ];
            })
            ->values()
            ->toArray();
    }

    /**
     * Fetch a held/draft invoice and format it for complete rehydration into the POS Alpine.js cart.
     *
     * ### Transaction Boundary: None (Read-Only)
     * - **Manages Transaction:** No. This is a read-only query method.
     * - **Side Effects:** None. Evaluates live stock levels to set advisory stock warnings without writes.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function getDraftInvoiceForRehydration(int $invoiceId, int $storeId): array
    {
        /** @var SaleInvoice|null $invoice */
        $invoice = SaleInvoice::where('id', $invoiceId)
            ->filterByStore($storeId)
            ->draft()
            ->with([
                'customer',
                'shippingDestination.store',
                'extraItems',
                'items.variant.product.category',
                'items.variant.store',
                'items.variant.unitOfMeasure',
                'items.variant.barcodes',
            ])
            ->first();

        if (! $invoice) {
            $existingInvoice = SaleInvoice::where('id', $invoiceId)
                ->filterByStore($storeId)
                ->first();

            if ($existingInvoice && $existingInvoice->status !== SaleInvoiceStatus::Draft) {
                throw DraftInvoiceUnavailableException::alreadySettled();
            }

            throw DraftInvoiceUnavailableException::notFound();
        }

        $cartItems = [];
        $hasStockWarning = false;
        $hasInactiveWarning = false;
        $missingItemsCount = 0;

        foreach ($invoice->items as $item) {
            $variant = $item->variant;
            if (! $variant) {
                $missingItemsCount++;

                continue;
            }

            $variantDto = PosProductVariantDTO::fromModel($variant);
            $requestedQty = (float) $item->quantity;
            $stockViolated = $requestedQty > $variantDto->stock;

            if ($stockViolated) {
                $hasStockWarning = true;
            }

            if (! $variantDto->isActive) {
                $hasInactiveWarning = true;
            }

            $cartItems[] = $variantDto->toCartItemArray(
                qty: $requestedQty,
                priceType: $item->price_type->value,
                discountType: $item->discount_type?->value ?? 'fixed',
                discountAmount: (float) ($item->unit_discount_amount ?? 0),
                stockWarning: $stockViolated,
            );
        }

        $extraItems = $invoice->extraItems->map(fn ($extra) => [
            'name' => $extra->name,
            'amount' => (float) $extra->amount,
            'action_type' => $extra->action_type->value,
            'notes' => $extra->notes,
        ])->toArray();

        $customerIsActive = $invoice->customer ? (bool) $invoice->customer->is_active : true;
        $shippingDestinationIsActive = $invoice->shippingDestination
            ? $invoice->shippingDestination->isEffectivelyActive()
            : true;

        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'hold_reference' => $invoice->hold_reference ?: '',
            'customer_id' => $invoice->customer_id,
            'customer_name' => $invoice->customer?->name ?? __('pos.walk_in'),
            'customer_is_active' => $customerIsActive,
            'payment_method' => $invoice->payment_method?->value ?? 'cash',
            'global_discount_type' => $invoice->discount_type?->value ?? 'fixed',
            'global_discount_amount' => (float) ($invoice->discount_amount ?? 0),
            'shipping_destination_id' => $invoice->shipping_destination_id,
            'shipping_destination_name' => $invoice->shippingDestination?->name,
            'shipping_destination_is_active' => $shippingDestinationIsActive,
            'shipping_cost' => (float) ($invoice->shipping_cost ?? 0),
            'shipping_address' => $invoice->shipping_address ?? '',
            'extra_items' => $extraItems,
            'cart_items' => $cartItems,
            'has_stock_warning' => $hasStockWarning,
            'has_inactive_warning' => $hasInactiveWarning,
            'has_missing_items_warning' => $missingItemsCount > 0,
            'missing_items_count' => $missingItemsCount,
        ];
    }

    /**
     * Discard (delete) an unneeded draft sale invoice and its cascaded relations.
     *
     * ### Transaction Boundary: Self-Contained (Boundary: `self`)
     * - **Manages Transaction:** Yes (`DB::transaction`).
     * - **Concurrency:** Pessimistically locks the target draft invoice (`lockForUpdate()`) to prevent race conditions.
     * - **Rollback:** Automatically rolls back on query, lock, or deletion failure.
     * - **Cascade:** Database foreign keys automatically cascade deletion to items and extra items.
     *
     * @throws DraftInvoiceUnavailableException|Throwable
     */
    public function discardDraftInvoice(int $invoiceId, int $storeId): bool
    {
        return DB::transaction(function () use ($invoiceId, $storeId): bool {
            /** @var SaleInvoice|null $invoice */
            $invoice = SaleInvoice::where('id', $invoiceId)
                ->filterByStore($storeId)
                ->lockForUpdate()
                ->first();

            if (! $invoice) {
                throw DraftInvoiceUnavailableException::notFound();
            }

            if (! $invoice->isDraft()) {
                throw DraftInvoiceUnavailableException::alreadySettled();
            }

            return (bool) $invoice->delete();
        });
    }
}
