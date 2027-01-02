<?php

namespace App\Services;

use App\Enums\DiscountType;
use App\Enums\InvoiceReturnStatus;
use App\Enums\MovementType;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseReturnStatus;
use App\Events\PurchaseReturnFinalized;
use App\Exceptions\PurchaseInvoiceException;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Handles the full transactional lifecycle of Purchase Invoices and Purchase Returns.
 *
 * Invoice finalization:
 *  1. Validates each line variant belongs to the invoice's store.
 *  2. Updates the variant's purchase_price to the invoice unit_cost.
 *  3. Calls InventoryService::recordMovement() to update stock and create ledger entry.
 *  4. Saves computed financial data on each item row.
 *  5. Calculates and saves invoice totals.
 *  6. Locks the invoice as Finalized.
 *
 * Return finalization:
 *  1. Validates items (store boundary + quantity does not exceed original).
 *  2. Records StockOut movements via InventoryService.
 *  3. Persists totals and locks the return as Finalized.
 *  4. Syncs the original invoice's return_status.
 *
 * All operations run in a single DB::transaction(). Any failure rolls back everything.
 */
class PurchaseInvoiceService
{
    public static function make(): static
    {
        return app(static::class);
    }

    // -------------------------------------------------------------------------
    // Invoice Methods
    // -------------------------------------------------------------------------

    /**
     * Authoritatively recalculates all financial totals for a persisted Purchase Invoice.
     *
     * This method is designed to run AFTER Filament has saved both the parent invoice
     * and its line items to the database (via afterCreate/afterSave hooks). It:
     *
     *  1. Loads items with their variant → product relationships.
     *  2. For each line item, computes subtotal, line_total, and freezes tax_rate/tax_amount at 0.0 for MVP.
     *  3. Aggregates all line subtotals and discounts into the invoice-level
     *     total_before_tax, total_tax_amount (0.0), and total_amount fields.
     *
     * This ensures the database always holds mathematically correct totals regardless
     * of what the frontend reactive calculations produced.
     *
     * ### Transaction Boundary: Self-Contained (Boundary: `self`)
     * - **Manages Transaction:** Yes (`DB::transaction`). Safe to call standalone or within Filament hooks.
     * - **Nesting:** If invoked inside an outer transaction (e.g. Filament `afterCreate`),
     *   it seamlessly participates in that outer transaction.
     * - **Concurrency:** Pessimistically locks (`lockForUpdate()`) the purchase invoice row.
     * - **Rollback:** Any calculation failure immediately rolls back all pending line item and header writes.
     *
     * @throws Throwable
     */
    public function recalculateTotals(PurchaseInvoice $invoice): void
    {
        DB::transaction(function () use ($invoice) {
            // Lock the invoice for update to prevent concurrent modifications
            /** @var PurchaseInvoice $invoice */
            $invoice = PurchaseInvoice::with('items.variant.product')
                ->lockForUpdate()
                ->findOrFail($invoice->id);

            $totalBeforeTax = 0;
            $totalTaxAmount = 0;
            $itemsTotalDiscount = 0;
            $itemsSubtotal = 0;

            foreach ($invoice->items as $item) {
                $quantity = (float) $item->quantity;
                $unitCost = (float) $item->unit_cost;
                // TAX FEATURE POSTPONED: Force tax rate to 0 for MVP
                $taxRate = 0.0;
                $subtotal = round($quantity * $unitCost, 2);
                $lineTotalDiscount = $item->lineTotalDiscount();

                $lineTotal = round($subtotal - $lineTotalDiscount, 2);
                $taxAmount = 0.0; // TAX FEATURE POSTPONED

                $item->update([
                    'subtotal' => $subtotal,
                    'line_total_discount' => $lineTotalDiscount,
                    'tax_rate' => $taxRate,
                    'tax_amount' => $taxAmount,
                    'line_total' => $lineTotal,
                ]);

                $itemsSubtotal += $subtotal;
                $itemsTotalDiscount += $lineTotalDiscount;
                $totalBeforeTax += $lineTotal;
                $totalTaxAmount += $taxAmount;
            }

            $extraItemsTotal = $invoice->calculateExtraItemsTotal();

            $globalDiscountType = $invoice->discount_type;
            $globalDiscountAmountVal = (float) $invoice->discount_amount;

            $globalDiscountAmount = 0.0;
            if ($globalDiscountType === DiscountType::Percentage) {
                $globalDiscountAmount = $totalBeforeTax * ($globalDiscountAmountVal / 100);
            } elseif ($globalDiscountType === DiscountType::Fixed) {
                $globalDiscountAmount = $globalDiscountAmountVal;
            }

            $grandTotalDiscount = $itemsTotalDiscount + $globalDiscountAmount;
            $totalAmount = $totalBeforeTax - $globalDiscountAmount + $extraItemsTotal;

            $invoice->update([
                'subtotal' => round($itemsSubtotal, 2),
                'global_discount_amount' => round($globalDiscountAmount, 2),
                'grand_total_discount' => round($grandTotalDiscount, 2),
                'total_before_tax' => round($totalBeforeTax, 2),
                'total_tax_amount' => round($totalTaxAmount, 2),
                'extra_items_total' => round($extraItemsTotal, 2),
                'total_amount' => round($totalAmount, 2),
            ]);
        });
    }

    /**
     * Finalize a purchase invoice: update variant purchase costs, increase stock, and lock as Finalized.
     *
     * Lifecycle steps:
     *  1. Validates each line variant belongs to the invoice's store.
     *  2. Updates the variant's purchase_price to the invoice unit_cost.
     *  3. Calls InventoryService::recordMovement() to update stock and create ledger entry.
     *  4. Saves computed financial data on each item row.
     *  5. Calculates and saves invoice totals.
     *  6. Locks the invoice as Finalized.
     *
     * ### Transaction Boundary: Self-Contained (Boundary: `self`)
     * - **Manages Transaction:** Yes (`DB::transaction`).
     * - **Nesting:** Participates in surrounding Filament save transactions when called from hooks.
     * - **Rollback:** Any failure (store boundary breach, missing items) rolls back stock changes and status.
     * - **Idempotency:** Re-checks status under pessimistic lock (`lockForUpdate()`); if already finalized, returns safely.
     * - **Stock Impact:** Atomically records `MovementType::Purchase` stock-in ledger entries via `InventoryService`.
     *
     * @throws PurchaseInvoiceException If store boundaries are violated or invoice has no items.
     * @throws Throwable
     */
    public function finalize(PurchaseInvoice $invoice): void
    {
        DB::transaction(function () use ($invoice) {
            /** @var PurchaseInvoice $invoice */
            $invoice = PurchaseInvoice::query()->where('id', $invoice->id)->lockForUpdate()->firstOrFail();
            // todo: check if we need to lock the invoice items also to avoid concurrency issues like phantom reads or no consestant reads
            if ($invoice->items()->count() === 0 && $invoice->extraItems()->count() === 0) {
                throw PurchaseInvoiceException::invoiceNoItemsOrExtras();
            }

            // Guard: re-check status inside the lock to prevent double-finalization
            if ($invoice->isFinalized()) {
                return;
            }

            SafeDeletionService::make()->assertStoreIsActive((int) $invoice->store_id);

            $invoice->load(['items.variant.product', 'items.variant.store']);

            foreach ($invoice->items as $item) {
                /** @var ?ProductVariant $variant */
                $variant = $item->variant;

                // Guard: variant must belong to the invoice's store (handle BelongsToStore filtering cross-store variants to null)
                if (! $variant || ! $variant->product || (int) $variant->product->store_id !== (int) $invoice->store_id) {
                    throw PurchaseInvoiceException::invoiceVariantWrongStore((int) $item->product_variant_id, (int) $invoice->store_id);
                }

                if (! $variant->isEffectivelyActive()) {
                    throw PurchaseInvoiceException::variantInactive($variant->full_qualified_name);
                }

                // Update the variant's purchase_price BEFORE calling InventoryService
                // so the ledger records the correct cost paid on this invoice.
                $variant->update(['purchase_price' => $item->unit_cost]);

                // Record the stock-in movement via the immutable ledger
                InventoryService::make()->recordMovement(
                    variant: $variant,
                    type: MovementType::StockIn,
                    quantity: (float) $item->quantity,
                    notes: "PI #{$invoice->invoice_number}",
                    reference: $invoice,
                );
            }

            // Lock the record
            $invoice->update([
                'status' => PurchaseInvoiceStatus::Finalized,
                'finalized_at' => now(),
                'finalized_by' => Auth::id(),
            ]);
        });
    }

    // -------------------------------------------------------------------------
    // Purchase Return Methods
    // -------------------------------------------------------------------------

    /**
     * Recalculate and persist all financial totals on a Draft PurchaseReturn.
     * Called from Filament afterCreate/afterSave hooks — mirrors recalculateTotals().
     */

    /**
     * Calculate the accurate unit refund for a PurchaseInvoiceItem.
     *
     * This handles prorating the global invoice discount across the returned item
     * according to its weight (value) within the invoice.
     *
     * @return array{unit_prorated_global_discount: float, effective_unit_refund: float}
     */
    public function calculateRefundBreakdown(PurchaseInvoiceItem $originalItem): array
    {
        // Retrieve the parent invoice of the item
        $originalInvoice = $originalItem->invoice;

        // Fallback: If no invoice is attached, return defaults using the raw unit cost
        if (! $originalInvoice) {
            return [
                'unit_prorated_global_discount' => 0.0,
                'effective_unit_refund' => (float) $originalItem->unit_cost,
            ];
        }

        // Ensure all items on the invoice are loaded so we can calculate total weights
        $originalInvoice->loadMissing('items');

        // Note: The 'subtotal' column on PurchaseInvoiceItem is the gross amount BEFORE item discounts.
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
     * Recalculate and persist all financial totals on a Draft PurchaseReturn.
     *
     * ### Transaction Boundary: Self-Contained (Boundary: `self`)
     * - **Manages Transaction:** Yes (`DB::transaction`).
     * - **Concurrency:** Acquires a pessimistic lock (`lockForUpdate()`) on the purchase return row.
     * - **Nesting:** Participates in surrounding Filament save transactions when called from hooks.
     *
     * @throws Throwable
     */
    public function recalculateReturnTotals(PurchaseReturn $return): void
    {
        DB::transaction(function () use ($return) {
            /** @var PurchaseReturn $return */
            $return = PurchaseReturn::query()->lockForUpdate()->findOrFail($return->id);
            $return->load('items.variant.product');

            $totalBeforeTax = 0;
            $totalTaxAmount = 0;

            foreach ($return->items as $item) {
                $quantity = (float) $item->quantity;
                $effectiveUnitRefund = (float) $item->effective_unit_refund;
                // TAX FEATURE POSTPONED: Force tax rate to 0 for MVP
                $taxRate = 0.0;

                $subtotal = round($quantity * $effectiveUnitRefund, 2);
                $taxAmount = round($subtotal * $taxRate / 100, 2);
                $lineTotal = round($subtotal + $taxAmount, 2);

                $item->update([
                    'subtotal' => $subtotal,
                    'tax_rate' => $taxRate,
                    'tax_amount' => $taxAmount,
                    'line_total' => $lineTotal,
                ]);

                $totalBeforeTax += $subtotal;
                $totalTaxAmount += $taxAmount;
            }

            $extraItemsTotal = $return->calculateExtraItemsTotal();

            $return->update([
                'subtotal' => round($totalBeforeTax, 2),
                'total_before_tax' => round($totalBeforeTax, 2),
                'total_tax_amount' => round($totalTaxAmount, 2),
                'extra_items_total' => round($extraItemsTotal, 2),
                'total_amount' => round($totalBeforeTax + $totalTaxAmount + $extraItemsTotal, 2),
            ]);
        });
    }

    /**
     * Finalize a purchase return.
     *
     * 1. Guard: return must have at least one item.
     * 2. Re-fetch with lockForUpdate() to prevent double-finalization.
     * 3. For each item: validate store boundary + validate qty does not exceed original.
     * 4. Call InventoryService::recordMovement(MovementType::PurchaseReturn) — StockOut.
     * 5. Persist totals via recalculateReturnTotals().
     * 6. Mark return as Finalized.
     * 7. Sync original invoice's return_status (if linked).
     *
     * All steps in a single DB::transaction(). Any failure rolls back everything.
     *
     * ### Transaction Boundary: Self-Contained (Boundary: `self`)
     * - **Manages Transaction:** Yes (`DB::transaction`).
     * - **Idempotency:** Safely exits without side-effects if the return is already finalized.
     * - **Concurrency:** Locks both the return document and original purchase invoice (`lockForUpdate()`).
     * - **Stock Impact:** Atomically records `MovementType::PurchaseReturn` stock-out ledger entries via `InventoryService`.
     *
     * @throws \RuntimeException If return quantities exceed original purchase or store boundary is violated.
     * @throws Throwable
     */
    public function finalizeReturn(PurchaseReturn $return, ?int $userId = null): void
    {
        DB::transaction(function () use ($return, $userId) {
            /** @var PurchaseReturn $return */
            $return = PurchaseReturn::query()->where('id', $return->id)->lockForUpdate()->firstOrFail();

            if ($return->isFinalized()) {
                return; // Idempotent — no-op if already finalized
            }

            SafeDeletionService::make()->assertStoreIsActive((int) $return->store_id);

            if ($return->items()->count() === 0 && $return->extraItems()->count() === 0) {
                throw PurchaseInvoiceException::returnNoItemsOrExtras();
            }

            if ($return->original_invoice_id) {
                // Lock the original invoice to serialize any concurrent returns for this invoice
                PurchaseInvoice::query()->where('id', $return->original_invoice_id)->lockForUpdate()->first();
            }

            $return->load('items.variant.product', 'originalInvoice.items');

            foreach ($return->items as $item) {
                /** @var ?ProductVariant $variant */
                $variant = $item->variant;

                // Guard: variant must belong to the return's store (handle BelongsToStore filtering cross-store variants to null)
                if (! $variant || ! $variant->product || (int) $variant->product->store_id !== (int) $return->store_id) {
                    throw PurchaseInvoiceException::returnVariantWrongStore((int) $item->product_variant_id, (int) $return->store_id);
                }

                // Guard: cannot return more than what remains un-returned on the original line or the current stock
                if ($item->original_item_id) {
                    $this->validateReturnLineQuantity($item);
                }

                // Record StockOut movement — goods physically leave the store to the vendor
                InventoryService::make()->recordMovement(
                    variant: $variant,
                    type: MovementType::PurchaseReturn,
                    quantity: (float) $item->quantity,
                    notes: "PR #{$return->return_number}",
                    reference: $return,
                );
            }

            $this->recalculateReturnTotals($return);

            $return->update([
                'status' => PurchaseReturnStatus::Finalized,
                'finalized_at' => now(),
                'finalized_by' => $userId ?? Auth::id(),
            ]);

            if ($return->original_invoice_id) {
                $this->syncInvoiceReturnStatus($return->originalInvoice);
            }
        });

        event(new PurchaseReturnFinalized($return));
    }

    /**
     * After finalizeReturn(), recompute the original invoice's return_status.
     * Looks at the sum of all finalized return quantities across all linked returns.
     */
    private function syncInvoiceReturnStatus(PurchaseInvoice $invoice): void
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
            $isFullyReturned && $hasAnyReturn => InvoiceReturnStatus::FullyReturned,
            $hasAnyReturn => InvoiceReturnStatus::PartiallyReturned,
            default => InvoiceReturnStatus::None,
        };

        $invoice->update(['return_status' => $returnStatus]);
    }

    /**
     * Validate that the return quantity on a line does not exceed the
     * remaining returnable quantity (original qty − already finalized return qty).
     *
     * @throws PurchaseInvoiceException
     */
    private function validateReturnLineQuantity(PurchaseReturnItem $item): void
    {
        /** @var PurchaseInvoiceItem|null $originalItem */
        $originalItem = $item->originalItem;

        if (! $originalItem) {
            return; // Cannot validate without the original — skip
        }

        $remainingReturnable = $originalItem->getRemainingReturnableQuantity($item->id);

        if ((float) $item->quantity > $remainingReturnable) {
            throw PurchaseInvoiceException::exceedsReturnableQuantity($remainingReturnable);
        }
    }
}
