<?php

namespace App\Services;

use App\Enums\CashSource;
use App\Enums\DiscountType;
use App\Enums\MovementType;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\SaleChannel;
use App\Enums\SaleInvoiceReturnStatus;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SaleReturnStatus;
use App\Exceptions\CashShiftException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\SaleInvoiceException;
use App\Exceptions\SaleReturnException;
use App\Models\CashShift;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceItem;
use App\Models\SaleReturnInvoice;
use App\Models\SaleReturnInvoiceItem;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Handles the full transactional lifecycle of Sale Invoices and Sale Return Invoices.
 *
 * Invoice finalization:
 *  1. Validates each line variant belongs to the invoice's store.
 *  2. Calls InventoryService::recordMovement() with MovementType::Sale to deduct stock.
 *  3. Saves computed financial data on each item row.
 *  4. Calculates and saves invoice totals.
 *  5. Locks the invoice as Finalized with payment method.
 *
 * Return finalization:
 *  1. Validates items (store boundary + quantity does not exceed original).
 *  2. Records StockIn movements via InventoryService.
 *  3. Persists totals and locks the return as Finalized.
 *  4. Syncs the original invoice's return_status.
 *
 * All state-mutating operations run within self-contained `DB::transaction()` blocks.
 * If called inside an outer transaction (such as Filament's `afterCreate` or `PosCheckoutService::checkout`),
 * they automatically participate in the surrounding transaction. Any failure rolls back everything.
 */
class SaleInvoiceService
{
    public static function make(): static
    {
        return app(static::class);
    }

    /**
     * Authoritatively recalculates all financial totals for a persisted Sale Invoice.
     *
     * This method is designed to run AFTER Filament has saved both the parent invoice
     * and its line items to the database (via afterCreate/afterSave hooks). It:
     *
     *  1. Loads items with their variant → product relationships.
     *  2. For each line item, computes subtotal, line_total, and freezes tax_rate/tax_amount at 0.0 for MVP.
     *  3. Aggregates all line subtotals and discounts into the invoice-level
     *     total_before_tax, total_tax_amount (0.0), and total_amount fields.
     *
     * ### Transaction Boundary: Self-Contained (Boundary: `self`)
     * - **Manages Transaction:** Yes (`DB::transaction`). Safe to call standalone or within Filament hooks.
     * - **Nesting:** If invoked inside an outer transaction (e.g., Filament `afterCreate` or `PosCheckoutService`),
     *   it seamlessly participates in that outer transaction.
     * - **Rollback:** Any business rule violation (e.g., wholesale minimum threshold, negative price, discount violation)
     *   throws an exception, triggering an automatic rollback of all pending writes.
     * - **Concurrency:** Pessimistically locks (`lockForUpdate()`) the invoice row and all invoice items.
     *
     * @throws SaleInvoiceException If wholesale threshold, non-negotiable status, or minimum price is breached.
     * @throws Throwable
     */
    public function recalculateTotals(SaleInvoice $invoice): void
    {
        DB::transaction(function () use ($invoice) {
            $invoice = $this->prepareInvoiceForCalculation($invoice);

            // Pass 1: Calculate individual item totals, validate minimums, and update line items
            [
                'subtotals_before_discount_sum' => $subtotalsBeforeDiscountSum,
                'subtotals_after_discount_sum' => $subtotalsAfterDiscountSum,
                'total_minimum_allowed' => $totalMinimumAllowed,
                'total_tax_amount' => $totalTaxAmount,
                'total_items_discount' => $totalItemsDiscount,
            ] = $this->processLineItems($invoice);

            // Determine the total global discount to apply to the invoice
            $globalInvoiceDiscount = $this->calculateGlobalDiscount($invoice, $subtotalsAfterDiscountSum);

            // The total before tax is the sum of all item subtotals minus the global discount
            $totalBeforeTax = $subtotalsAfterDiscountSum - $globalInvoiceDiscount;

            // Enforce that the global discount does not push the invoice total below the absolute minimum
            if (round($totalBeforeTax, 2) < round($totalMinimumAllowed, 2)) {
                throw SaleInvoiceException::invoiceDiscountBreachesMinimumTotal();
            }

            $grandTotalDiscount = $totalItemsDiscount + $globalInvoiceDiscount;

            $shippingCost = (float) ($invoice->shipping_cost ?? 0);
            $extraItemsTotal = $invoice->calculateExtraItemsTotal();
            $totalAmount = max(0, $totalBeforeTax + $totalTaxAmount + $shippingCost + $extraItemsTotal);

            // Persist the final invoice totals
            $this->updateInvoiceTotals($invoice, [
                'subtotal' => round($subtotalsBeforeDiscountSum, 2),
                'global_discount_amount' => round($globalInvoiceDiscount, 2),
                'grand_total_discount' => round($grandTotalDiscount, 2),
                'extra_items_total' => round($extraItemsTotal, 2),
                'total_before_tax' => round($totalBeforeTax, 2),
                'total_tax_amount' => round($totalTaxAmount, 2),
                'total_amount' => round($totalAmount, 2),
            ]);
        });
    }

    /**
     * Re-fetch the invoice and lock it for update to prevent concurrent modifications,
     * and eager load related models, locking items to ensure data consistency during calculation.
     */
    private function prepareInvoiceForCalculation(SaleInvoice $invoice): SaleInvoice
    {
        $lockedInvoice = SaleInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
        $lockedInvoice->load(['items' => fn ($query) => $query->lockForUpdate()]);
        $lockedInvoice->load('items.variant.product');
        $lockedInvoice->load('extraItems');

        return $lockedInvoice;
    }

    /**
     * Pass 1: Line Item Calculation & Minimums
     *
     * @throws SaleInvoiceException
     */
    private function processLineItems(SaleInvoice $invoice): array
    {
        $subtotalsBeforeDiscountSum = 0.0;
        $subtotalsAfterDiscountSum = 0.0;
        $totalMinimumAllowed = 0.0;
        $totalTaxAmount = 0.0;
        $totalItemsDiscount = 0.0;

        foreach ($invoice->items as $item) {
            /** @var ?ProductVariant $variant */
            $variant = $item->variant;

            // Guard: ensure the variant actually belongs to the same store as the invoice
            if (! $variant || ! $variant->product || (int) $variant->product->store_id !== (int) $invoice->store_id) {
                throw SaleInvoiceException::variantWrongStore((int) $item->product_variant_id, (int) $invoice->store_id);
            }

            $quantity = (float) $item->quantity;

            if ($item->price_type === PriceType::Wholesale && ! $variant->wholesale_enabled) {
                throw SaleInvoiceException::wholesaleNotEnabled($variant->full_qualified_name);
            }

            // Assert Wholesale Minimum Quantity Threshold is Met
            if ($item->price_type === PriceType::Wholesale &&
                $variant->hasWholesaleQtyThreshold() &&
                $quantity < (float) $variant->wholesale_qty_threshold) {
                throw SaleInvoiceException::wholesaleMinQtyBreached(
                    $variant->full_qualified_name,
                    (float) $variant->wholesale_qty_threshold
                );
            }

            $unitPrice = $variant->getBasePrice($item->price_type);

            // Assign the fresh unit price to the item so that all discount calculations
            // use the new price instead of the old one from the database.
            $item->unit_price = $unitPrice;

            $isNegotiable = $variant->isPriceNegotiable($item->price_type);
            $minPrice = $variant->getMinimumAllowedPrice($item->price_type);

            $unitDiscountValue = $item->monetary_unit_discount_amount;

            if ($unitDiscountValue > 0 && ! $isNegotiable) {
                throw SaleInvoiceException::itemNotNegotiable($variant->full_qualified_name);
            }

            // Assert Price Does not Go Below Minimum
            $unitPriceAfterUnitDiscount = $unitPrice - $unitDiscountValue;
            if ($unitDiscountValue > 0 && round($unitPriceAfterUnitDiscount, 2) < round($minPrice, 2)) {
                throw SaleInvoiceException::itemBelowMinimum($variant->full_qualified_name, $minPrice);
            }

            $lineTotalDiscount = $item->lineTotalDiscount();
            $itemSubtotalBeforeDiscount = $unitPrice * $quantity;
            $itemSubtotalAfterItemDiscount = $itemSubtotalBeforeDiscount - $lineTotalDiscount;

            $minimumAllowedSubtotal = $minPrice * $quantity;

            // Tax Calculation
            $taxRate = 0.0; // TAX FEATURE POSTPONED
            $taxAmount = round($itemSubtotalAfterItemDiscount * $taxRate / 100, 2);
            $lineTotal = round($itemSubtotalAfterItemDiscount + $taxAmount, 2);

            // Update item in database
            $item->update([
                'unit_price' => $unitPrice,
                'line_total_discount' => round($lineTotalDiscount, 2),
                'subtotal' => round($itemSubtotalBeforeDiscount, 2),
                'tax_rate' => $taxRate,
                'tax_amount' => $taxAmount,
                'line_total' => $lineTotal,
            ]);

            $subtotalsBeforeDiscountSum += $itemSubtotalBeforeDiscount;
            $subtotalsAfterDiscountSum += $itemSubtotalAfterItemDiscount;
            $totalMinimumAllowed += $minimumAllowedSubtotal;
            $totalTaxAmount += $taxAmount;
            $totalItemsDiscount += $lineTotalDiscount;
        }

        return [
            'subtotals_before_discount_sum' => $subtotalsBeforeDiscountSum,
            'subtotals_after_discount_sum' => $subtotalsAfterDiscountSum,
            'total_minimum_allowed' => $totalMinimumAllowed,
            'total_tax_amount' => $totalTaxAmount,
            'total_items_discount' => $totalItemsDiscount,
        ];
    }

    /**
     * Calculate the total global discount value based on the initial subtotals sum.
     */
    private function calculateGlobalDiscount(SaleInvoice $invoice, float $subtotalsAfterDiscountSum): float
    {
        $globalInvoiceDiscount = 0.0;

        if ($invoice->discount_type && $invoice->discount_amount > 0) {
            $discountAmount = (float) $invoice->discount_amount;

            if ($invoice->discount_type === DiscountType::Fixed) {
                $globalInvoiceDiscount = min($discountAmount, $subtotalsAfterDiscountSum);
            } else {
                $discountAmount = min($discountAmount, 100);
                $globalInvoiceDiscount = $subtotalsAfterDiscountSum * ($discountAmount / 100);
            }
        }

        return $globalInvoiceDiscount;
    }

    /**
     * Update the main invoice record in the database with the aggregated totals.
     */
    private function updateInvoiceTotals(SaleInvoice $invoice, array $totals): void
    {
        $invoice->update($totals);
    }

    /**
     * Finalize a sale invoice — enforce channel shift rule, deduct stock, and lock the record as Finalized.
     *
     * Lifecycle steps:
     *  1. For `SaleChannel::BackOffice`, locks the finalizer's open shift first (canonical lock order).
     *  2. Locks the invoice row and exits early if already finalized (idempotent).
     *  3. For `SaleChannel::BackOffice`, enforces `back_office_require_open_shift`.
     *  4. Validates each line variant belongs to the invoice's store and deducts stock via `InventoryService`.
     *  5. Locks the invoice as Finalized (attaching `cash_shift_id` on back-office path; preserving POS value on `SaleChannel::Pos`).
     *
     * ### Transaction Boundary: Self-Contained (Boundary: `self`)
     * - **Manages Transaction:** Yes (`DB::transaction`, attempts: 3).
     * - **Nesting:** If invoked within an outer transaction (e.g., `PosCheckoutService::checkout` or Filament hook),
     *   it seamlessly participates in that outer transaction.
     * - **Rollback:** Failure at any point (e.g. `CashShiftException`, `InsufficientStockException`, store boundary violation)
     *   aborts the transaction and rolls back all stock deductions and status changes.
     * - **Idempotency:** Re-checks status under row lock (`lockForUpdate()`) before shift checks; if already finalized, returns safely.
     *
     * @throws CashShiftException If back-office open shift is required and the finalizer has none open.
     * @throws InsufficientStockException If available stock is insufficient.
     * @throws SaleInvoiceException If store boundary is violated, wholesale is disabled, or invoice has no items.
     * @throws Throwable
     */
    public function finalize(
        SaleInvoice $invoice,
        SaleChannel $channel = SaleChannel::BackOffice,
        ?int $userId = null,
    ): void {
        DB::transaction(function () use ($invoice, $channel, $userId): void {
            $actorId = $userId ?? Auth::id();
            $activeShift = null;
            $cashShiftService = null;

            // Lock order: finalizer's open shift first on back-office finalize, matching checkout() and closeShift().
            if ($channel === SaleChannel::BackOffice) {
                $cashShiftService = CashShiftService::make();
                $activeShift = $actorId !== null
                    ? $cashShiftService->getActiveShift((int) $invoice->store_id, (int) $actorId, lockForUpdate: true)
                    : null;
            }

            /** @var SaleInvoice $invoice */
            $invoice = SaleInvoice::query()->where('id', $invoice->id)->lockForUpdate()->firstOrFail();

            // Guard: re-check status inside the lock before shift rules so idempotent retries never fail.
            if ($invoice->isFinalized()) {
                return;
            }

            SafeDeletionService::make()->assertStoreIsActive((int) $invoice->store_id);

            // Guard: ensure the invoice actually has items or extra items before finalizing
            if ($invoice->items()->count() === 0 && $invoice->extraItems()->count() === 0) {
                throw SaleInvoiceException::noItemsOrExtras();
            }

            if ($channel === SaleChannel::BackOffice) {
                $cashShiftService->assertShiftRequirementMet((int) $invoice->store_id, $activeShift, SaleChannel::BackOffice);
            }

            // Eager load the required relationships for inventory deduction
            $invoice->load([
                'items.variant.product',
                'items.variant.store',
                'extraItems',
            ]);

            // Iterate through each item to deduct stock
            foreach ($invoice->items as $item) {
                /** @var ProductVariant $variant */
                $variant = $item->variant;

                // Guard: ensure the variant actually belongs to the same store as the invoice
                if (! $variant || ! $variant->product || (int) $variant->product->store_id !== (int) $invoice->store_id) {
                    throw SaleInvoiceException::variantWrongStore((int) $item->product_variant_id, (int) $invoice->store_id);
                }

                if (! $variant->isEffectivelyActive()) {
                    throw SaleInvoiceException::variantInactive($variant->full_qualified_name);
                }

                if ($item->price_type === PriceType::Wholesale && ! $variant->wholesale_enabled) {
                    throw SaleInvoiceException::wholesaleNotEnabled($variant->full_qualified_name);
                }

                // Record the stock-out movement via the immutable ledger
                // InventoryService validates sufficient stock and throws InsufficientStockException if not enough
                InventoryService::make()->recordMovement(
                    variant: $variant,
                    type: MovementType::Sale,
                    quantity: (float) $item->quantity, // The amount being sold (deducted)
                    notes: "SI #{$invoice->invoice_number}", // Reference note for the movement
                    reference: $invoice, // Polymorphic relation link to this invoice
                );
            }

            $updatePayload = [
                'status' => SaleInvoiceStatus::Finalized,
                'finalized_at' => now(), // Record the exact moment it was finalized
                'finalized_by' => $actorId, // Record the user who finalized it
            ];

            if ($channel === SaleChannel::BackOffice) {
                $updatePayload['cash_shift_id'] = $activeShift?->id;
            }

            // Lock the invoice record by updating its status and timestamp
            $invoice->update($updatePayload);
        }, 3);
    }

    // -------------------------------------------------------------------------
    // Sale Return Methods
    // -------------------------------------------------------------------------

    /**
     * Calculates the exact refund breakdown for a single item being returned.
     *
     * This function determines how much of the invoice's global discount was applied
     * to this specific item and calculates the actual
     * monetary amount to refund per unit (effective_unit_refund).
     *
     * ### Transaction Boundary: None (Read-Only)
     * - **Manages Transaction:** No. This is a read-only mathematical calculation.
     * - **Side Effects:** None. Performs zero database writes.
     *
     * @param  SaleInvoiceItem  $originalItem  The original invoice item being returned
     * @return array{unit_prorated_global_discount: float, effective_unit_refund: float}
     */
    public function calculateRefundBreakdown(SaleInvoiceItem $originalItem): array
    {
        // Retrieve the parent invoice of the item
        $originalInvoice = $originalItem->invoice;

        // Fallback: If no invoice is attached, return defaults using the raw unit price
        if (! $originalInvoice) {
            return [
                'unit_prorated_global_discount' => 0.0,
                'effective_unit_refund' => (float) $originalItem->unit_price,
            ];
        }

        // Ensure all items on the invoice are loaded so we can calculate total weights
        $originalInvoice->loadMissing('items');

        // Note: The 'subtotal' column on SaleInvoiceItem is the gross amount BEFORE item discounts.
        // To get the true value of the items after item-level discounts, we MUST subtract
        // 'line_total_discount' from 'subtotal'. This is mathematically correct.
        $subtotalsAfterItemDiscountSum = $originalInvoice->subtotalsAfterItemDiscountSum();

        // Fetch the global discount applied to the entire invoice
        $globalDiscount = (float) $originalInvoice->global_discount_amount;

        // Calculate the specific item's value after its own line discount is applied
        $itemSubtotalAfterItemDiscount = (float) $originalItem->subtotal - (float) $originalItem->line_total_discount;
        $originalQuantity = (float) $originalItem->quantity;

        // Calculate how much of the global discount belongs to this specific item line
        $proratedGlobalDiscount = 0.0;
        if ($subtotalsAfterItemDiscountSum > 0) {
            // Find the percentage (weight) of this item's value relative to the whole invoice
            $weight = $itemSubtotalAfterItemDiscount / $subtotalsAfterItemDiscountSum;

            // Multiply the total global discount by this item's weight to get its prorated share
            $proratedGlobalDiscount = $weight * $globalDiscount;
        }

        // The effective total refund for the entire line is its discounted subtotal minus its share of the global discount
        $effectiveLineRefund = $itemSubtotalAfterItemDiscount - $proratedGlobalDiscount;

        // Divide by the original quantity to get the final refund amounts for a single unit
        $unitProratedGlobalDiscount = $originalQuantity > 0 ? ($proratedGlobalDiscount / $originalQuantity) : 0;
        $effectiveUnitRefund = $originalQuantity > 0 ? ($effectiveLineRefund / $originalQuantity) : 0;

        // Return the final values rounded to 4 decimal places for precision
        return [
            'unit_prorated_global_discount' => round($unitProratedGlobalDiscount, 4),
            'effective_unit_refund' => round($effectiveUnitRefund, 4),
        ];
    }

    /**
     * Recalculate and persist all financial totals on a Draft SaleReturnInvoice.
     *
     * ### Transaction Boundary: Self-Contained (Boundary: `self`)
     * - **Manages Transaction:** Yes (`DB::transaction`).
     * - **Concurrency:** Acquires a pessimistic lock (`lockForUpdate()`) on the return invoice row.
     * - **Nesting:** Participates in surrounding Filament save transactions when called from hooks.
     *
     *
     * @throws Throwable
     */
    public function recalculateReturnTotals(SaleReturnInvoice $return): void
    {
        DB::transaction(function () use ($return) {
            // Lock the return row to serialize concurrent saves on the same draft.
            // Items and extraItems don't need separate locks — the parent lock
            // prevents any concurrent recalculation from interleaving.
            $return = SaleReturnInvoice::lockForUpdate()->findOrFail($return->id);

            $return->load(['items', 'extraItems']);

            $itemsRefundTotal = 0.0;

            foreach ($return->items as $returnItem) {
                $itemRefundTotal = round((float) $returnItem->effective_unit_refund * (float) $returnItem->quantity, 2);

                $returnItem->update([
                    'item_refund_total' => $itemRefundTotal,
                ]);

                $itemsRefundTotal += $itemRefundTotal;
            }

            $extraItemsTotal = $return->calculateExtraItemsTotal();

            $totalRefundAmount = round($itemsRefundTotal + $extraItemsTotal, 2);

            $return->update([
                'items_refund_total' => round($itemsRefundTotal, 2),
                'extra_items_total' => round($extraItemsTotal, 2),
                'total_refund_amount' => $totalRefundAmount,
            ]);
        });
    }

    /**
     * Finalize a sale return: lock shift & return, enforce shift/cash-source rules, restock inventory, and sync invoice status.
     *
     * ### Transaction Boundary: Self-Contained (Boundary: `self`)
     * - **Manages Transaction:** Yes (`DB::transaction`, attempts: 3).
     * - **Idempotency:** Safely exits without side-effects if the return is already finalized (checked before shift rules).
     * - **Concurrency:** Acquires locks in canonical order: finalizer's open `cash_shift` → `sale_return_invoice` → `sale_invoice` → `product_variants`.
     * - **Stock Impact:** Atomically records `MovementType::SaleReturn` stock-in ledger entries via `InventoryService`.
     *
     * @throws CashShiftException If back-office open shift or cash source rules are violated.
     * @throws SaleReturnException If return quantities exceed original purchase, items are missing, or store boundary is violated.
     * @throws Throwable
     */
    public function finalizeReturn(SaleReturnInvoice $return, ?int $userId = null): void
    {
        DB::transaction(function () use ($return, $userId): void {
            $actorId = $userId ?? Auth::id();
            $cashShiftService = CashShiftService::make();

            // Lock order: finalizer's open shift first, matching checkout() and closeShift() to prevent deadlock cycles.
            $activeShift = $actorId !== null
                ? $cashShiftService->getActiveShift((int) $return->store_id, (int) $actorId, lockForUpdate: true)
                : null;

            /** @var SaleReturnInvoice $return */
            $return = SaleReturnInvoice::lockForUpdate()->findOrFail($return->id);

            if ($return->isFinalized()) {
                return; // Idempotent — no-op if already finalized
            }

            SafeDeletionService::make()->assertStoreIsActive((int) $return->store_id);

            if ($return->items()->count() === 0 && $return->extraItems()->count() === 0) {
                throw SaleReturnException::noItemsOrExtras();
            }

            // Intentional (D1): all sale returns (including POS F9 launches) follow back_office_require_open_shift under the 2-key model.
            $cashShiftService->assertShiftRequirementMet((int) $return->store_id, $activeShift, SaleChannel::BackOffice);

            if ($return->refund_method === null) {
                throw SaleReturnException::refundMethodRequired();
            }

            $resolvedCashSource = $this->resolveReturnCashSource($return, $activeShift);

            if ($return->original_invoice_id) {
                // Lock the original invoice to serialize any concurrent returns for this invoice
                /** @var SaleInvoice $originalInvoice */
                $originalInvoice = SaleInvoice::lockForUpdate()->findOrFail($return->original_invoice_id);

                if (! $originalInvoice->isFinalized()) {
                    throw SaleReturnException::originalInvoiceNotFinalized();
                }
            }

            $return->load('items.variant.product', 'originalInvoice.items', 'extraItems');

            foreach ($return->items as $item) {
                /** @var ?ProductVariant $variant */
                $variant = $item->variant;

                // Guard: variant must belong to the return's store (handle BelongsToStore filtering cross-store variants to null)
                if (! $variant || ! $variant->product || (int) $variant->product->store_id !== (int) $return->store_id) {
                    throw SaleReturnException::variantWrongStore((int) $item->product_variant_id, (int) $return->store_id);
                }

                $this->validateReturnLineQuantity($item);

                // Record StockIn movement — goods physically return to the store
                InventoryService::make()->recordMovement(
                    variant: $variant,
                    type: MovementType::SaleReturn,
                    quantity: (float) $item->quantity,
                    notes: "SR #{$return->return_number}",
                    reference: $return,
                );
            }

            $return->update([
                'status' => SaleReturnStatus::Finalized,
                'finalized_at' => now(),
                'finalized_by' => $actorId,
                'cash_shift_id' => $activeShift?->id,
                'refund_cash_source' => $resolvedCashSource,
            ]);

            if ($return->original_invoice_id) {
                $this->syncInvoiceReturnStatus($return->originalInvoice);
            }
        }, 3);

        // We will dispatch an event if needed in the future, e.g. SaleReturnFinalized
        // event(new SaleReturnFinalized($return));
    }

    /**
     * Enforce cash source rules when finalizing a sale return.
     *
     * Intentional (D2): cash source (`Drawer` vs. `StoreSafe`) is only tracked when a cash return
     * is finalized under an open shift; finalizing without an open shift clears it to `null`.
     *
     * @throws CashShiftException
     */
    private function resolveReturnCashSource(SaleReturnInvoice $return, ?CashShift $activeShift): ?CashSource
    {
        if ($return->refund_method !== PaymentMethod::Cash || $activeShift === null) {
            return null;
        }

        if ($return->refund_cash_source === null) {
            throw CashShiftException::cashSourceRequiredForOpenShift();
        }

        return $return->refund_cash_source;
    }

    private function syncInvoiceReturnStatus(SaleInvoice $invoice): void
    {
        $invoice->load('items');

        $isFullyReturned = true;
        $hasAnyReturn = false;

        foreach ($invoice->items as $originalItem) {
            $returnedQty = $originalItem->getFinalizedReturnedQuantity();
            $originalQty = (float) $originalItem->quantity;

            if ($returnedQty > 0) {
                $hasAnyReturn = true;
            }

            if ($returnedQty < $originalQty) {
                $isFullyReturned = false;
            }
        }

        $returnStatus = match (true) {
            // The only scenario where $isFullyReturned is true but $hasAnyReturn is false is
            // if the foreach loop never executes — i.e., the invoice has zero items.
            $isFullyReturned && $hasAnyReturn => SaleInvoiceReturnStatus::FullyReturned,
            $hasAnyReturn => SaleInvoiceReturnStatus::PartiallyReturned,
            default => SaleInvoiceReturnStatus::None,
        };

        $invoice->update(['return_status' => $returnStatus]);
    }

    /**
     * Validate that the return quantity on a line does not exceed the
     * remaining returnable quantity (original qty − already finalized return qty).
     *
     * Note: The caller must eager load the `variant` relationship on the items
     * before calling this inside a loop to prevent N+1 query issues.
     *
     * @throws SaleReturnException
     */
    private function validateReturnLineQuantity(SaleReturnInvoiceItem $item): void
    {
        $originalItem = $item->originalItem;

        if (! $originalItem) {
            throw SaleReturnException::missingOriginalItem($item->variant->full_qualified_name);
        }

        $remainingReturnable = $originalItem->getRemainingReturnableQuantity($item->id);

        if ((float) $item->quantity > $remainingReturnable) {
            throw SaleReturnException::exceedsReturnableQuantity(
                $remainingReturnable,
                $item->variant->full_qualified_name
            );
        }
    }
}
