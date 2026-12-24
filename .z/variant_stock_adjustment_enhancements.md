# Variant Stock Adjustment UX & Architecture Enhancements

## 1. Context & Architectural Invariant

In `app/Filament/Resources/Products/RelationManagers/VariantsRelationManager.php`, the `quantity` field on the Variant Edit modal is intentionally **disabled** and **not dehydrated** (`dehydrated(fn (string $operation): bool => $operation !== 'edit')`).

`product_variants.quantity` is a **cached balance**, while `inventory_movements` is the **immutable single source of truth**. Every stock mutation after variant creation must go through `App\Services\InventoryService` to preserve:

1. **Auditability & Anti-Theft Protection:** Direct overwrites leave no `inventory_movements` record, no user attribution, and no adjustment reason (`damaged`, `expired`, `shrinkage`, `stocktake_correction`), permanently breaking ledger reconciliation (`Opening Stock + SUM(IN) - SUM(OUT) == quantity`).
2. **Concurrency & Lost-Update Prevention:** If a manager opens the Edit modal to change a price while stock is `95`, and a cashier sells `5` units at the POS before the manager clicks Save, dehydrating `quantity` would overwrite `90` back to `95`.
3. **Permission Separation:** Users with `update_product` (editing names, pricing, barcodes, low-stock thresholds) should not automatically gain permission to change stock levels (`adjust_stock`).
4. **Atomic Locking:** `InventoryService::recordMovement()` acquires `SELECT ... FOR UPDATE` inside `DB::transaction()` and performs atomic `increment()` / `decrement()` alongside creating the immutable movement row.

---

## 2. Option A (Recommended): Keep Read-Only + Upgrade Stock Adjustment UX

Keep `quantity` permanently read-only on the Edit modal (no raw overwrite ever), and eliminate the workflow friction:

### 2.1 Inline `Adjust Stock` Hint Action Inside the Edit Modal
- Add a Filament `->hintAction(...)` directly on the disabled `quantity` input when `$operation === 'edit'` **and** `$user->can('adjust_stock')`.
- Reuse a single shared modal schema / action handler between the table row `adjustStock` action and the inline hint action.
- After `InventoryService::adjustStock()` succeeds, refresh the displayed `quantity` state in the Edit modal via `$set('quantity', $record->fresh()->quantity)`.

### 2.2 Add a 3rd Adjustment Mode: "Set Exact Quantity" (Physical Count / Recount)
- Support three modes in `Adjust Stock`:
  - **Add (+)**
  - **Subtract (-)**
  - **Set Exact Quantity (=)**
- When **Set Exact Quantity** is selected, display a live delta preview (e.g., `Current: 95 -> New: 82 (Change: -13)`).
- Pass `expected_current_quantity` from when the modal opened into `InventoryService`, verify it against the live locked quantity under `lockForUpdate()`, and abort with a clear warning if a concurrent POS sale or receiving happened while the modal was open.

### 2.3 Quick Link to Movement History
- Add a secondary hint action or link inside the Inventory section pointing directly to `InventoryMovementResource` pre-filtered by `variant_id`.

### 2.4 Code Hygiene Improvements Spotted in `VariantsRelationManager`
- **Exclude `AdjustmentReason::OpeningStock`** from the manual `adjustStock` reason dropdown (opening stock is reserved for initial variant creation).
- **Throw `Halt` on `InsufficientStockException`:** Currently, catching `InsufficientStockException` inside the `adjustStock` action sends a danger notification without halting, allowing the modal to close. Throw `(new \Filament\Support\Exceptions\Halt())->rollBackDatabaseTransaction(true);` so the modal stays open and the user can fix the quantity.
- **Native Filament Enum Contracts:** Implement `Filament\Support\Contracts\HasLabel` (and `HasColor` if needed) on `App\Enums\AdjustmentReason` and `App\Enums\MovementDirection`, then pass the enum class directly to `->options(...)` instead of manual `collect(...)->mapWithKeys(...)` mapping.

---

## 3. Option B (Optional): Setting & Permission-Gated Inline Edit (Still Ledger-Backed)

If a specific merchant workflow requires direct inline editing of `quantity` inside the Edit modal:

- **Gating:** Controlled by **both** a store setting (e.g., `allow_inline_stock_edit`, default `false` in `StoreSchema`) **and** the `adjust_stock` permission (or a dedicated permission such as `inline_edit_stock`).
- **Non-Negotiable Safety Rules:**
  1. Never dehydrate `quantity` directly to Eloquent on the variant update query.
  2. Compare the submitted `quantity` against the original value loaded when the modal opened.
  3. Only if the value actually changed: dynamically reveal and require `adjustment_reason` (plus `notes` when `AdjustmentReason::Other` is chosen) inside the Inventory section.
  4. Perform an optimistic concurrency check against the live DB quantity inside `DB::transaction()` under `lockForUpdate()`.
  5. Route the calculated delta through `InventoryService::adjustStock()`.

---

## 4. Relationship to Bulk Stocktake (`INV-008`)

Single-variant adjustments (both Option A and Option B) are designed for quick, ad-hoc corrections. Full physical inventory counts across multiple products/variants should remain part of the planned **Stocktake (`INV-008`)** count sheet workflow tracked in `.z/srs.md`.
