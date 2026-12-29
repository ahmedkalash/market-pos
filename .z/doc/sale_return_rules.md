# Sale Return Invoices — Complete Domain Rules, Refund Math & Architecture Reference

> **Last Updated:** 2026-12-22
>
> **Purpose:** This document is the **single source of truth** for the entire **Sale Return Invoice** domain (`SaleReturnInvoiceResource`, `SaleInvoiceService` return lifecycle, prorated global-discount refund math, returnable quantity quotas, extra items, negative-total validation, cash-shift refund integration, thermal return receipt printing, concurrency lock order, RBAC boundaries, and Filament v4 UI).
>
> **Reproducibility Standard:** A developer handed **only** this document — without seeing the codebase and without any verbal clarification — should be able to reproduce the exact same Sale Return Invoice feature end-to-end.
>
> **Authority:** Every table column, SQL type, foreign-key delete rule, index name, enum backing value, formula, permission string, Filament field, lifecycle hook, error path, and edge case has been verified directly against the **live implemented codebase**.
>
> **Related Documentation:**
> - [`sale_invoice_pos_rules.md`](./sale_invoice_pos_rules.md) — Back-Office Sale Invoices, POS Terminal, and the POS `F9` Sale Return quick-lookup modal.
> - [`cash_shift_rules.md`](./cash_shift_rules.md) — Full Cash Shift lifecycle, drawer reconciliation formulas, dual store shift settings (`pos_require_open_shift` vs. `back_office_require_open_shift`), and decisions D1–D7.
>
> **For Future Developers & Fresh AI Sessions:** Read Section 13 before auditing, refactoring, or questioning business logic. Intentional decisions (`R1`–`R7`) are **not bugs** and must not be changed without explicit product-owner approval.

---

## Table of Contents

1. [Feature Overview, Entry Points & End-to-End Lifecycle](#1-feature-overview-entry-points--end-to-end-lifecycle)
2. [Database Schema, Models & Indexes](#2-database-schema-models--indexes)
3. [Backed Enums & Domain Exceptions](#3-backed-enums--domain-exceptions)
4. [Prorated Global-Discount Refund Math (`calculateRefundBreakdown`)](#4-prorated-global-discount-refund-math-calculaterefundbreakdown)
5. [Return Totals Recalculation, Overrides & Negative-Total Rules](#5-return-totals-recalculation-overrides--negative-total-rules)
6. [Returnable Quantity Quotas & Parent `return_status` Synchronization](#6-returnable-quantity-quotas--parent-return_status-synchronization)
7. [Cash Shift & Refund Source Integration](#7-cash-shift--refund-source-integration)
8. [Permissions, Roles & Multi-Tenant Scope Boundaries](#8-permissions-roles--multi-tenant-scope-boundaries)
9. [Back-Office Filament v4 UI, Form, Pages & Table Specification](#9-back-office-filament-v4-ui-form-pages--table-specification)
10. [Thermal Return Receipt Printing](#10-thermal-return-receipt-printing)
11. [Concurrency, Locking Order, Idempotency & Inventory Restocking](#11-concurrency-locking-order-idempotency--inventory-restocking)
12. [Edge-Case & Corner-Case Resolution Matrix](#12-edge-case--corner-case-resolution-matrix)
13. [Intentional Product Decisions & Known Implementation Nuances](#13-intentional-product-decisions--known-implementation-nuances)
14. [Application Layer File Map](#14-application-layer-file-map)
15. [Test Suite Coverage Map](#15-test-suite-coverage-map)
16. [End-to-End Developer Reproduction Checklist](#16-end-to-end-developer-reproduction-checklist)

---

## 1. Feature Overview, Entry Points & End-to-End Lifecycle

### 1.1 What Sale Return Invoices Do

A **Sale Return Invoice** (`SR-YYYY-XXXXXX`) records a full, partial, or multi-stage customer return against an existing **Finalized** `SaleInvoice`. It:

- Prorates **both** line-level discounts **and** the original invoice's `global_discount_amount` proportionally down to 4-decimal per-unit refund values (`effective_unit_refund`).
- Allows authorized users (`override_sale_return_refund_amount`) to override `effective_unit_refund`.
- Supports invoice-level return adjustments via `sale_return_extra_items` (e.g., restocking fees as subtractions, goodwill credits or refunded delivery fees as additions), while enforcing `total_refund_amount >= 0` on the form.
- Enforces remaining returnable quantity quotas strictly against **Finalized** returns (with pessimistic locking on the original `SaleInvoice`).
- Atomically restocks returned goods back into store inventory via immutable `inventory_movements` ledger rows (`MovementType::SaleReturn`, `MovementDirection::In`).
- Updates the parent `SaleInvoice.return_status` (`none` → `partially_returned` → `fully_returned`).
- Integrates cash refunds with the finalizing user's open `CashShift` under `SaleChannel::BackOffice` (`stores.back_office_require_open_shift`), tracking `cash_shift_id`, `refund_method`, and `refund_cash_source` (`drawer` vs. `store_safe`).

### 1.2 All 3 Entry Points

| Entry Point | Route / Trigger | Behavior |
| :--- | :--- | :--- |
| **1. Direct Back-Office Create** | `/app/sale-return-invoices/create` | Opens empty return form; user searches original invoice by exact `invoice_number` (`SaleInvoice::returnable()`). |
| **2. Back-Office Sale Invoice Action** | View or Table **"Create Return"** on a Finalized `SaleInvoice` | Navigates to `SaleReturnInvoiceResource::getUrl('create', ['original_invoice_id' => $invoice->id])` and pre-hydrates invoice metadata automatically. |
| **3. POS Terminal `F9` Lookup Modal** | `F9` / Header **Sale Return** button inside `/app/pos` | Lets cashier search by exact `invoice_number` (cross-store fallback for company-level users) or pick from the 6 most recent returnable invoices; links to `CreateSaleReturnInvoice` with `?original_invoice_id={id}`. |

### 1.3 Complete End-to-End Lifecycle Diagram

```text
+======================================================================================+
|                           1. ORIGINAL INVOICE LOOKUP                                 |
+======================================================================================+
  Manual invoice_number input  OR  ?original_invoice_id={id} (from SaleInvoice / POS F9)
         |
         v
  SaleInvoice::query()->returnable()   [status = finalized AND return_status != fully_returned]
         |
         +-- Not found / Draft / FullyReturned --> Warning toast + Error sound (or ignored on URL pre-fill)
         +-- Found --> Hydrate original_invoice_id, customer_id (nullable = Walk-In), store_id,
                       refund_method (from original payment_method, fallback Cash),
                       refund_cash_source (Drawer if Cash & user has open shift in store, else null)


+======================================================================================+
|                        2. DRAFT ASSEMBLY (CREATE OR EDIT)                            |
+======================================================================================+
  - [Return All Items] button -> adds every line with max_returnable > 0 at qty = max_returnable
  - [Product Search Select]   -> adds single line at qty = 1 (blocks duplicate or max <= 0)
  - calculateRefundBreakdown() computes unit_prorated_global_discount & effective_unit_refund (4 dp)
  - Optional: override effective_unit_refund (ONLY if user has override_sale_return_refund_amount)
  - Optional: add Extra Items (from forSaleReturn() presets or custom Addition / Subtraction)
  - Live summary: items_refund_total + extra_items_total = total_refund_amount
  - If total_refund_amount < 0 -> warning toast + Error sound + form validation error (minValue: 0)
  - Header/Form actions:
      * [Save as Draft] -> SR-YYYY-XXXXXX via SequenceService::next(SaleReturn)
                           afterValidate(): strips qty <= 0 rows; allows extra-items-only
                           afterCreate()/afterSave(): recalculateReturnTotals()
                           NO stock movement, NO open shift required, cash_shift_id = null
      * [Edit Draft]    -> store_id & invoice_number_input locked; refund_cash_source preserved unless non-cash
      * [Delete Draft]  -> hard delete allowed on Drafts only (requires delete_sale_return)


+======================================================================================+
|            3. FINALIZATION (Create&Finalize / Edit / View / Table Action)            |
+======================================================================================+
  SaleInvoiceService::finalizeReturn(SaleReturnInvoice $return, ?int $userId = null)
  [DB::transaction(..., attempts: 3)]
         |
         1. Lock finalizer's open cash_shifts row in return.store_id (if any) [lockForUpdate]
         2. Lock sale_return_invoices row                                    [lockForUpdate]
         3. Idempotency guard: if return.isFinalized() -> return immediately (no-op)
         4. Guard: items()->count() > 0 OR extraItems()->count() > 0
         5. Shift guard (D1): assertShiftRequirementMet(store_id, activeShift, SaleChannel::BackOffice)
         6. Method guard: refund_method !== null  (else SaleReturnException::refundMethodRequired)
         7. Cash source resolution (D2):
              - non-cash OR no open shift  -> null
              - Cash + open shift + null   -> CashShiftException::cashSourceRequiredForOpenShift
              - Cash + open shift + source -> Drawer or StoreSafe
         8. Lock original_invoice_id (sale_invoices) [lockForUpdate]
              - Assert originalInvoice.isFinalized() (else SaleReturnException::originalInvoiceNotFinalized)
         9. For each return line item:
              - Assert variant.product.store_id === return.store_id
              - Assert originalItem exists
              - Assert quantity <= originalItem.getRemainingReturnableQuantity(item.id)
              - InventoryService::recordMovement(MovementType::SaleReturn [IN], qty, "SR #{return_number}", $return)
        10. Update return: status = finalized, finalized_at, finalized_by, cash_shift_id, refund_cash_source
        11. syncInvoiceReturnStatus(originalInvoice): none -> partially_returned -> fully_returned


+======================================================================================+
|                       4. IMMUTABLE FINALIZED RETURN                                  |
+======================================================================================+
  - Read-only forever (Edit URL returns 403 Forbidden; Delete/Edit hidden; no bulk delete)
  - 80mm thermal receipt printable via GET /print/invoice/sale_return/{id}
  - If cash + drawer + shift-linked: reduces shift expected_cash
  - If cash + store_safe + shift-linked: audit-only in shift breakdown (no drawer deduction)
```

---

## 2. Database Schema, Models & Indexes

### 2.1 `sale_return_invoices` Table (`App\Models\SaleReturnInvoice`)

Migrations:
- `2026_05_30_150921_create_sale_return_invoices_table.php`
- `2026_12_19_003856_add_refund_method_and_cash_shift_columns_to_sale_return_invoices_table.php`
- `2026_12_22_001221_add_cash_shift_and_sale_return_filter_indexes.php`

Traits: `BelongsToCompany`, `BelongsToStore`, `HasFactory`.

| Column | SQL Type / Precision | Nullable / Default | Eloquent Cast / Enum | Notes |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `BIGINT UNSIGNED` PK | NOT NULL, auto-inc | `int` | Primary key |
| `company_id` | `BIGINT UNSIGNED` FK | NOT NULL | `int` | FK → `companies.id` (`cascadeOnDelete`) |
| `store_id` | `BIGINT UNSIGNED` FK | NOT NULL | `int` | FK → `stores.id` (`cascadeOnDelete`); inherited from original invoice |
| `cash_shift_id` | `BIGINT UNSIGNED` FK | NULL | `int\|null` | FK → `cash_shifts.id` (`nullOnDelete`); attached on finalize |
| `customer_id` | `BIGINT UNSIGNED` FK | NULL | `int\|null` | FK → `customers.id` (`nullOnDelete`); `null` = Walk-In Customer |
| `original_invoice_id` | `BIGINT UNSIGNED` FK | NOT NULL | `int` | FK → `sale_invoices.id` (**`restrictOnDelete`** — prevents deleting any invoice with linked returns) |
| `return_number` | `VARCHAR(255)` | NOT NULL | `string` | Unique per company; format `SR-YYYY-XXXXXX` |
| `status` | `ENUM('draft', 'finalized')` | NOT NULL, `'draft'` | `SaleReturnStatus` | Immutable once `'finalized'` |
| `refund_method` | `VARCHAR(30)` | NULL | `PaymentMethod` | Indexed; required on Create/Edit and finalize |
| `refund_cash_source` | `VARCHAR(20)` | NULL | `CashSource` | Only set on Cash returns finalized under an open shift |
| `return_reason` | `TEXT` | NOT NULL | `string` | Required explanation from user/cashier |
| `items_refund_total` | `DECIMAL(12,2)` | NOT NULL, `0.00` | `decimal:2` | Sum of all `item_refund_total` rows |
| `extra_items_total` | `DECIMAL(12,2)` | NOT NULL, `0.00` | `decimal:2` | Net signed sum of `sale_return_extra_items` (can be negative) |
| `total_refund_amount` | `DECIMAL(12,2)` | NOT NULL, `0.00` | `decimal:2` | `round(items_refund_total + extra_items_total, 2)` |
| `notes` | `TEXT` | NULL | `string\|null` | Optional free-text notes |
| `returned_at` | `DATE` | NOT NULL | `date` | Return date (UI caps `maxDate(now())`) |
| `finalized_at` | `TIMESTAMP` | NULL | `datetime` | Exact timestamp when finalized |
| `finalized_by` | `BIGINT UNSIGNED` FK | NULL | `int\|null` | FK → `users.id` (`nullOnDelete`) |
| `created_by` | `BIGINT UNSIGNED` FK | NULL | `int\|null` | FK → `users.id` (`nullOnDelete`) |
| `created_at` / `updated_at` | `TIMESTAMP` | NULL | `datetime` | Standard Laravel timestamps |

#### Indexes on `sale_return_invoices`

| Index Name / Columns | Type | Purpose |
| :--- | :--- | :--- |
| `('company_id', 'return_number')` | **UNIQUE** | Per-company unique return numbers |
| `('company_id', 'original_invoice_id')` | Index | Fast lookups of all returns for a given sale invoice |
| `('store_id', 'returned_at')` | Index | Date-range reporting within a store |
| `('refund_method')` | Index | Refund-method filtering |
| `sale_return_invoices_shift_refund_idx` `('cash_shift_id', 'status', 'refund_method', 'refund_cash_source')` | Compound | Shift breakdown `GROUP BY` reconciliation query |
| `sale_return_invoices_company_cash_source_idx` `('company_id', 'refund_cash_source')` | Compound | Back-office cash-source filtering |

#### Relationships, Helpers & Query Scopes on `SaleReturnInvoice`

- **Relations:** `originalInvoice()`, `cashShift()`, `customer()`, `items()`, `extraItems()`, `createdBy()` (`->withoutGlobalScopes()`), `finalizedBy()` (`->withoutGlobalScopes()`).
- **Instance Helpers:** `isFinalized(): bool`, `isDraft(): bool`, `calculateExtraItemsTotal(): float`.
- **Query Scopes (`#[Scope]`):** `finalized()`, `draft()`, `filterByCashShift(int $cashShiftId)`.

---

### 2.2 `sale_return_invoice_items` Table (`App\Models\SaleReturnInvoiceItem`)

Migrations:
- `2026_05_30_150926_create_sale_return_invoice_items_table.php`
- `2026_06_05_180356_rename_prorated_global_discount_in_sale_return_invoice_items_table.php`
- `2026_09_10_152706_add_purchase_price_to_sale_invoice_items_tables.php`

| Column | SQL Type / Precision | Nullable / Default | Eloquent Cast | Notes |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `BIGINT UNSIGNED` PK | NOT NULL, auto-inc | `int` | Primary key |
| `sale_return_invoice_id` | `BIGINT UNSIGNED` FK | NOT NULL | `int` | FK → `sale_return_invoices.id` (`cascadeOnDelete`) |
| `product_variant_id` | `BIGINT UNSIGNED` FK | NOT NULL | `int` | FK → `product_variants.id` (**`restrictOnDelete`**) |
| `original_item_id` | `BIGINT UNSIGNED` FK | NOT NULL | `int` | FK → `sale_invoice_items.id` (**`restrictOnDelete`**) |
| `quantity` | `DECIMAL(12,3)` | NOT NULL | `decimal:3` | Quantity returned (supports fractional units) |
| `unit_price` | `DECIMAL(12,4)` | NOT NULL | `decimal:4` | Base unit price snapshot from original `SaleInvoiceItem` |
| `purchase_price` | `DECIMAL(15,4)` | NULL | *(none)* | Cost snapshot copied from `originalItem->purchase_price` |
| `unit_discount_amount` | `DECIMAL(12,4)` | NOT NULL, `0.0000` | `decimal:4` | Snapshot of `originalItem->monetary_unit_discount_amount` |
| `unit_prorated_global_discount` | `DECIMAL(12,4)` | NOT NULL, `0.0000` | `decimal:4` | Renamed from `prorated_global_discount`; per-unit share of global invoice discount |
| `effective_unit_refund` | `DECIMAL(12,4)` | NOT NULL, `0.0000` | `decimal:4` | Final per-unit refund after all discount layers (or authorized override) |
| `item_refund_total` | `DECIMAL(12,2)` | NOT NULL, `0.00` | `decimal:2` | `round(effective_unit_refund × quantity, 2)` |
| `notes` | `TEXT` | NULL | `string\|null` | Optional per-line return note |
| `created_at` / `updated_at` | `TIMESTAMP` | NULL | `datetime` | Standard Laravel timestamps |

- **Relations:** `saleReturnInvoice()`, `variant()` (`product_variant_id`), `originalItem()` (`original_item_id`).
- **Computed Accessor:** `lineTotalDiscount` returns `(float) ($this->unit_discount_amount * $this->quantity)`.

---

### 2.3 `sale_return_extra_items` Table (`App\Models\SaleReturnExtraItem`)

Migrations:
- `2026_05_30_150935_create_sale_return_extra_items_table.php`
- `2026_06_08_122348_drop_is_refundable_from_extra_items_tables.php` (dropped `is_refundable`)

| Column | SQL Type / Precision | Nullable / Default | Eloquent Cast / Enum | Notes |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `BIGINT UNSIGNED` PK | NOT NULL, auto-inc | `int` | Primary key |
| `sale_return_invoice_id` | `BIGINT UNSIGNED` FK | NOT NULL | `int` | FK → `sale_return_invoices.id` (`cascadeOnDelete`) |
| `name` | `VARCHAR(255)` | NOT NULL | `string` | Adjustment label (e.g., `"Restocking Fee"`, `"Goodwill Credit"`) |
| `action_type` | `ENUM('addition', 'subtraction')` | NOT NULL | `ExtraItemActionType` | Determines sign of `signed_amount` |
| `amount` | `DECIMAL(12,2)` | NOT NULL | `decimal:2` | Always stored positive |
| `notes` | `TEXT` | NULL | `string\|null` | Optional note (`maxLength(255)` in form) |
| `created_at` / `updated_at` | `TIMESTAMP` | NULL | `datetime` | Standard Laravel timestamps |

- **Computed Accessor:** `signed_amount` returns `+(float) $amount` for `Addition`, `-(float) $amount` for `Subtraction`.
- **Presets:** Loaded via `InvoiceExtraItemPreset::query()->forSaleReturn()` (`invoice_type = InvoiceType::SaleReturn`).

---

### 2.4 Document Sequencing (`sequences` Table)

Migration: `2026_05_31_160945_add_sale_return_to_sequences_type_enum.php`.

- `SequenceType::SaleReturn` = `'sale_return'`
- Prefix: **`'SR'`**
- Format: **`SR-{YEAR}-{6-digit zero-padded}`** (e.g., `SR-2026-000009`)
- Generated inside an active DB transaction via `SequenceService::make()->next($companyId, SequenceType::SaleReturn)` using `lockForUpdate()`.

---

## 3. Backed Enums & Domain Exceptions

### 3.1 Backed Enums

Persisted enum backing values are **immutable storage keys** — change labels only in `lang/en/` and `lang/ar/`.

| Enum Class | Cases & Immutable Backing Values | Filament Color (`HasColor`) | DB Column Type | Role in Sale Returns |
| :--- | :--- | :--- | :--- | :--- |
| `SaleReturnStatus` | `Draft = 'draft'`, `Finalized = 'finalized'` | `Draft`: `gray`, `Finalized`: `success` | `ENUM` | Return lifecycle status |
| `PaymentMethod` | `Cash = 'cash'`, `Card = 'card'`, `MobileWallet = 'mobile_wallet'`, `Instapay = 'instapay'` | `Cash`: `success`, `Card`: `info`, `MobileWallet`: `warning`, `Instapay`: `primary` | `VARCHAR(30)` (indexed) | `refund_method` |
| `CashSource` | `Drawer = 'drawer'`, `StoreSafe = 'store_safe'` | `Drawer`: `warning`, `StoreSafe`: `info` | `VARCHAR(20)` | `refund_cash_source` |
| `ExtraItemActionType` | `Addition = 'addition'`, `Subtraction = 'subtraction'` | `Addition`: `success`, `Subtraction`: `danger` | `ENUM` | Extra item sign |
| `SaleInvoiceReturnStatus` | `None = 'none'`, `PartiallyReturned = 'partially_returned'`, `FullyReturned = 'fully_returned'` | `None`: `gray`, `PartiallyReturned`: `warning`, `FullyReturned`: `danger` | `ENUM` | Synced on parent `SaleInvoice` |
| `MovementType::SaleReturn` | `'sale_return'` | `success` (`MovementDirection::In`) | `VARCHAR` / Ledger | Restocking movement type |

### 3.2 Domain Exceptions

| Exception Class | Factory / Trigger | When Thrown |
| :--- | :--- | :--- |
| `SaleReturnException` *(extends `BusinessLogicException`)* | `refundMethodRequired()` | `finalizeReturn()` called while `refund_method === null` |
| `SaleReturnException` *(extends `BusinessLogicException`)* | `originalInvoiceNotFinalized()` | `finalizeReturn()` called when linked `originalInvoice` is not `Finalized` |
| `CashShiftException` *(extends `BusinessLogicException`)* | `backOfficeOpenShiftRequired()` | `back_office_require_open_shift = true` and finalizer has no open shift in store |
| `CashShiftException` *(extends `BusinessLogicException`)* | `cashSourceRequiredForOpenShift()` | `refund_method === Cash`, finalizer HAS an open shift, and `refund_cash_source === null` |
| `\RuntimeException` | Empty return | `items()->count() === 0 && extraItems()->count() === 0` (`sale_return.no_items_or_extras`) |
| `\RuntimeException` | Store boundary breach | `(int) $variant->product->store_id !== (int) $return->store_id` |
| `\RuntimeException` | Missing original item | `$item->originalItem` is `null` (`sale_return.missing_original_item`) |
| `\RuntimeException` | Quota exceeded | `(float) $item->quantity > $originalItem->getRemainingReturnableQuantity($item->id)` (`sale_return.exceeds_returnable_quantity_for_item`) |

---

## 4. Prorated Global-Discount Refund Math (`calculateRefundBreakdown`)

### 4.1 Why Proration Is Required

A `SaleInvoice` can carry **two** layers of discounts:
1. **Line-level discount** (`sale_invoice_items.line_total_discount` / `monetary_unit_discount_amount`)
2. **Global invoice-level discount** (`sale_invoices.global_discount_amount`)

If a customer returns a single item from an invoice that received a global discount, refunding only `unit_price - unit_discount` would **over-refund** the customer. `SaleInvoiceService::calculateRefundBreakdown(SaleInvoiceItem $originalItem)` proportionally distributes the global discount across all lines based on each line's **post-line-discount weight**.

### 4.2 Exact Algorithm

```text
if originalItem->invoice is null:
    return [
        'unit_prorated_global_discount' => 0.0,
        'effective_unit_refund'         => (float) originalItem.unit_price,
    ]

originalInvoice->loadMissing('items')

subtotals_after_item_discount_sum = SUM(item.subtotalAfterItemDiscount() for all items on originalInvoice)
global_discount                   = (float) originalInvoice.global_discount_amount
item_subtotal_after_item_discount = (float) originalItem.subtotal - (float) originalItem.line_total_discount
original_quantity                 = (float) originalItem.quantity

prorated_global_discount = 0.0
if subtotals_after_item_discount_sum > 0:
    weight                   = item_subtotal_after_item_discount / subtotals_after_item_discount_sum
    prorated_global_discount = weight * global_discount

effective_line_refund         = item_subtotal_after_item_discount - prorated_global_discount
unit_prorated_global_discount = original_quantity > 0 ? (prorated_global_discount / original_quantity) : 0
effective_unit_refund         = original_quantity > 0 ? (effective_line_refund / original_quantity) : 0

return [
    'unit_prorated_global_discount' => round(unit_prorated_global_discount, 4),
    'effective_unit_refund'         => round(effective_unit_refund, 4),
]
```

### 4.3 Worked Numerical Example

Original Sale Invoice:
- **Item A:** Qty `2`, Unit Price `100.00`, Fixed Unit Discount `10.00` → `subtotal = 200.00`, `line_total_discount = 20.00`, `subtotalAfterItemDiscount = 180.00`
- **Item B:** Qty `1`, Unit Price `120.00`, No Discount → `subtotal = 120.00`, `line_total_discount = 0.00`, `subtotalAfterItemDiscount = 120.00`
- `subtotals_after_item_discount_sum = 180.00 + 120.00 = 300.00`
- **Global Fixed Discount:** `30.00` → `total_before_tax = 270.00`

Prorated Refund Breakdown:
| Line | Weight | Prorated Global Discount (Line) | `unit_prorated_global_discount` | `effective_unit_refund` | Full Line Return |
| :--- | :---: | :---: | :---: | :---: | :---: |
| **Item A** (qty 2) | `180 / 300 = 60%` | `0.60 × 30 = 18.00` | `18 / 2 = 9.0000` | `(180 - 18) / 2 = 81.0000` | `2 × 81.0000 = 162.00` |
| **Item B** (qty 1) | `120 / 300 = 40%` | `0.40 × 30 = 12.00` | `12 / 1 = 12.0000` | `(120 - 12) / 1 = 108.0000` | `1 × 108.0000 = 108.00` |
| **Total** | `100%` | `30.00` | — | — | **`270.00`** (`= total_before_tax`) |

### 4.4 Scope & Precision Rules

- Original invoice `shipping_cost` and original invoice `extra_items` are **NOT** automatically prorated into item refunds. To refund delivery fees or deduct restocking/damage fees, add them explicitly as `sale_return_extra_items`.
- **4-decimal storage for per-unit fields:** `unit_price`, `unit_discount_amount`, `unit_prorated_global_discount`, and `effective_unit_refund` use `DECIMAL(12,4)` to eliminate rounding drift when returning partial quantities of an invoice line across multiple return documents.
- **2-decimal rounding for line & invoice totals:** `item_refund_total`, `items_refund_total`, `extra_items_total`, and `total_refund_amount` are rounded with `round(..., 2)`.

---

## 5. Return Totals Recalculation, Overrides & Negative-Total Rules

### 5.1 Line-Level Total

```text
item_refund_total = round(effective_unit_refund × quantity, 2)
```

### 5.2 Server Recalculation (`SaleInvoiceService::recalculateReturnTotals`)

Runs inside `DB::transaction()` with `SaleReturnInvoice::lockForUpdate()->findOrFail($return->id)`:

1. Loads `items` and `extraItems`.
2. For each item: sets `item_refund_total = round((float) $item->effective_unit_refund * (float) $item->quantity, 2)` and accumulates `$itemsRefundTotal`.
3. Computes `$extraItemsTotal = $return->calculateExtraItemsTotal()` (`SUM(signed_amount)`).
4. Computes `$totalRefundAmount = round($itemsRefundTotal + $extraItemsTotal, 2)`.
5. Updates `items_refund_total`, `extra_items_total`, and `total_refund_amount` on the return header.

### 5.3 Manual Refund Override (`override_sale_return_refund_amount`)

- On `SaleReturnInvoiceForm`, the `effective_unit_refund` field is **disabled unless `$user->can('override_sale_return_refund_amount')`** and always `->dehydrated()` so calculated values persist.
- Only `company_admin` holds `override_sale_return_refund_amount` by default (neither `store_manager` nor `cashier` has it).
- `recalculateReturnTotals()` **respects the persisted `effective_unit_refund`** instead of recomputing it from `calculateRefundBreakdown()`, ensuring authorized overrides survive save & finalize.

### 5.4 Extra Items & Negative-Total Validation (Key Difference vs. Sale Invoices)

- Extra items adjust the refund total (`Addition` = `+amount`, `Subtraction` = `-amount`), e.g., restocking fee (`-`), goodwill credit (`+`), or refunded shipping fee (`+`).
- **Form-level hard validation (`SaleReturnInvoiceForm`):**
  - `items_refund_total` has `->minValue(0)`.
  - `total_refund_amount` has **`->minValue(0)`**.
  - Whenever `calcTotalAmount()` produces `$totalRefundAmount < 0`, it:
    1. Fires a warning toast (`sale_invoice.negative_total_warning` / `sale_invoice.deductions_exceed_total_message`).
    2. Dispatches `SoundType::Error`.
    3. Immediately calls `$livewire->resetValidation('data.total_refund_amount'); $livewire->validateOnly('data.total_refund_amount');` to display the inline validation error and block submission.
- **Exact zero (`0.00`) is valid** (e.g., `100.00` items − `100.00` restocking fee = `0.00`).
- **Additions expand the subtraction budget** (e.g., `100.00` items + `50.00` goodwill − `120.00` fee = `30.00` is valid).
- **Important distinction from Sale Invoices:** Sale Invoices clamp `total_amount` to `max(0, raw_total)` on the server; Sale Returns **reject negative totals** on the Filament form (`minValue(0)`) because a return invoice cannot record a negative payout (see `R4` & `R8a`).

---

## 6. Returnable Quantity Quotas & Parent `return_status` Synchronization

### 6.1 Remaining Returnable Quantity Calculation (`SaleInvoiceItem`)

```text
finalized_returned_qty = SUM(sale_return_invoice_items.quantity)
                         WHERE original_item_id = originalItem.id
                           AND sale_return_invoice.status = 'finalized'
                           AND (if $excludeReturnItemId !== null: id != $excludeReturnItemId)

remaining_returnable_qty = max(0.0, (float) originalItem.quantity - finalized_returned_qty)
```

Three critical business rules:
1. **Only `Finalized` returns consume quota.** Multiple `Draft` returns may coexist referencing the same original invoice lines; quota is strictly enforced during `finalizeReturn()` under a row lock on `original_invoice_id`.
2. **Self-exclusion parameter (`$excludeReturnItemId`):** Passed on Edit form hydration (`mutateRelationshipDataBeforeFillUsing`) and inside `validateReturnLineQuantity()` during `finalizeReturn()` so a return line never counts against itself.
3. **NOT capped by current physical stock:** Unlike Purchase Returns (which send goods *out* to a vendor and require physical stock), Sale Returns bring goods **back into** store inventory (`MovementType::SaleReturn` = `StockIn`). Therefore, `getRemainingReturnableQuantity()` delegates purely to `getInvoiceReturnableQuantity()`.

### 6.2 Parent `SaleInvoice.return_status` Synchronization

Executed at the end of `SaleInvoiceService::finalizeReturn()` while `originalInvoice` is locked via `lockForUpdate()`:

```text
$isFullyReturned = true
$hasAnyReturn    = false

for each $originalItem in $invoice->items:
    $returnedQty = $originalItem->getFinalizedReturnedQuantity()
    $originalQty = (float) $originalItem->quantity

    if $returnedQty > 0:
        $hasAnyReturn = true
    if $returnedQty < $originalQty:
        $isFullyReturned = false

$returnStatus = match (true):
    $isFullyReturned && $hasAnyReturn => SaleInvoiceReturnStatus::FullyReturned
    $hasAnyReturn                     => SaleInvoiceReturnStatus::PartiallyReturned
    default                           => SaleInvoiceReturnStatus::None
```

- The `&& $hasAnyReturn` guard ensures a zero-item (fee-only) original invoice never flips falsely to `FullyReturned`.
- Once `return_status` reaches `FullyReturned`, `SaleInvoice::returnable()` excludes it from both Back-Office lookup and POS `F9` modal search.

---

## 7. Cash Shift & Refund Source Integration

> For complete Cash Shift drawer reconciliation formulas, `CashShiftResource`, and decisions D1–D7, see [`cash_shift_rules.md`](./cash_shift_rules.md). Below is the exact contract enforced on Sale Returns:

1. **Two-key enforcement model (D1):** All Sale Returns — **including returns launched via POS `F9`** — follow `stores.back_office_require_open_shift` (`SaleChannel::BackOffice`).
2. **`refund_method`:** Auto-populated from `originalInvoice->payment_method` (fallback `PaymentMethod::Cash`). Required on Create/Edit; enforced non-null inside `finalizeReturn()` via `SaleReturnException::refundMethodRequired()`.
3. **`refund_cash_source` (`Drawer` vs. `StoreSafe`) — Single Source of Truth at Finalization (D2):**
   - Non-cash refund (`card`, `mobile_wallet`, `instapay`) → `refund_cash_source = null` (does not affect drawer cash; shown in shift breakdown audit section).
   - Cash refund + **no open shift** (`back_office_require_open_shift = false`) → `cash_shift_id = null` and `refund_cash_source = null` automatically on finalize.
   - Cash refund + **open shift** + `refund_cash_source === null` → **blocked** with `CashShiftException::cashSourceRequiredForOpenShift()`.
   - Cash refund + **open shift** + `Drawer` → deducts from shift's `expected_cash`.
   - Cash refund + **open shift** + `StoreSafe` → audit trail only; does **not** deduct from shift's `expected_cash`.
4. **Schema-Free Confirmation Modal + Amber Warning Callout:** `SaleReturnInvoiceForm::finalizeModalDescription()` dynamically appends an inline amber warning box (`⚠️ ...`) on `Edit`, `View`, and `Table` finalize modals **only** when: `refund_method === Cash`, `refund_cash_source` is filled, user has **no open shift** in that store, and `back_office_require_open_shift = false`.
5. **Draft Preservation on Edit vs. Create:**
   - `CreateSaleReturnInvoice` clears `refund_cash_source = null` whenever non-cash OR no open shift.
   - `EditSaleReturnInvoice` clears `refund_cash_source = null` **only** when `refund_method !== Cash`, preserving a cashier's saved `Drawer`/`StoreSafe` choice if a manager without a shift edits notes on the Draft.
6. **Live Sync Listener:** Both `CreateSaleReturnInvoice` and `EditSaleReturnInvoice` listen to `#[On('cash-shift-updated')]` dispatched by `HeaderCashShiftSwitcher` so opening/closing a shift updates `refund_cash_source` without a full page reload.

---

## 8. Permissions, Roles & Multi-Tenant Scope Boundaries

### 8.1 Role → Permission Matrix (`config/company_permissions.php` & `config/company_standard_roles.php`)

| Permission String | `company_admin` | `store_manager` | `cashier` | `stock_clerk` | `accountant` |
| :--- | :---: | :---: | :---: | :---: | :---: |
| `view_any_sale_return` | Yes | Yes | Yes | No | Yes |
| `view_sale_return` | Yes | Yes | Yes | No | Yes |
| `create_sale_return` | Yes | Yes | Yes | No | No |
| `update_sale_return` | Yes | Yes | Yes | No | No |
| `delete_sale_return` | Yes | Yes | No | No | No |
| `delete_any_sale_return` | *(blocked by `canDeleteAny() => false`)* | *(blocked)* | No | No | No |
| `finalize_sale_return` | Yes | Yes | Yes | No | No |
| `override_sale_return_refund_amount` | **Yes** | **No** | **No** | **No** | **No** |

### 8.2 Resource & Page Authorization Guards

- `SaleReturnInvoiceResource::canViewAny()` → `view_any_sale_return`
- `SaleReturnInvoiceResource::canView()` → `view_sale_return`
- `SaleReturnInvoiceResource::canCreate()` → `create_sale_return`
- `SaleReturnInvoiceResource::canEdit()` → `update_sale_return` AND `!$record->isFinalized()`
- `SaleReturnInvoiceResource::canDelete()` → `delete_sale_return` AND `!$record->isFinalized()`
- `SaleReturnInvoiceResource::canDeleteAny()` → **always `false`**
- `EditSaleReturnInvoice::mount()` → `abort_if($this->record->isFinalized(), 403, __('sale_return.cannot_edit_finalized'))`
- `#[Locked] public bool $shouldFinalize = false;` on both `CreateSaleReturnInvoice` and `EditSaleReturnInvoice` (prevents Livewire payload tampering)
- Explicit `$this->authorize('finalize_sale_return')` inside `afterCreate()` and `afterSave()` before calling `finalizeReturn()`
- `CreateSaleReturnInvoice` **`createAndFinalize`** action uses `->authorize(['create_sale_return', 'finalize_sale_return'])`

### 8.3 Multi-Tenant & Store Isolation

- `BelongsToCompany` and `BelongsToStore` global scopes isolate all queries automatically.
- `store_id` is **always** inherited from the original `SaleInvoice` (rendered as disabled `Select` for company-level users and disabled `Hidden` for store-level users; dehydrated on Create, **not** dehydrated on Edit).
- `finalizeReturn()` explicitly asserts `(int) $variant->product->store_id === (int) $return->store_id` before recording any stock movement.

---

## 9. Back-Office Filament v4 UI, Form, Pages & Table Specification

### 9.1 Resource Configuration (`SaleReturnInvoiceResource`)

- Navigation Group: `__('sale_invoice.sales')`
- Icon: `heroicon-o-arrow-uturn-left`
- Sort Order: `20`
- Record Title Attribute: `return_number`
- Navigation Badge: Count of `Draft` sale returns (`warning` color; `null` when 0)
- Pages: `index` (`/`), `create` (`/create`), `view` (`/{record}`), `edit` (`/{record}/edit`)

### 9.2 Form Schema (`SaleReturnInvoiceForm`)

Wrapped in `Fieldset::make('global_disable')` with `wire:loading.attr="disabled"` to prevent Livewire state overwrites during live requests.

#### Section 1 — Sale Return Metadata (4 Columns)

| Field | Component & Key Options |
| :--- | :--- |
| `invoice_number_input` | `TextInput`, required, `dehydrated(false)`, `live(onBlur: true)`, `stateBindingModifiers(['blur', 'trim'])`, search prefix icon, pre-filled from `?original_invoice_id=`, disabled on `edit`. Changing clears `items`, `extraItems`, and metadata, searches `SaleInvoice::query()->returnable()->where('invoice_number', $state)`, dispatches `SoundType::ScanAdd` (found) or `Error` (not found). |
| `original_invoice_id` | `Hidden`, required, default from request query param via Octane-safe `getCachedOriginalInvoice()` (`->returnable()`). |
| `customer_id` | `Select`, Walk-In placeholder (`__('pos.walk_in')`), disabled + `dehydrated(true)`, nullable. |
| `store_id` | `Select` (visible company-level) / `Hidden` (visible store-level), required, disabled, dehydrated on Create only (`$operation !== 'edit'`). |
| `returned_at` | `DatePicker`, `native(false)`, `displayFormat('d/m/Y')`, `default(now())`, `maxDate(now())`, required. |
| `refund_method` | `Select(PaymentMethod::class)`, `native(false)`, required, live, default from original invoice (fallback `Cash`). Switching away from `Cash` clears `refund_cash_source`; switching to `Cash` with an open shift defaults `refund_cash_source = Drawer`. |
| `refund_cash_source` | `Select(CashSource::class)`, `native(false)`, `dehydrated(true)`. Visible & required on Create/Edit **only** when `refund_method === Cash` AND `hasActiveShiftForStore($storeId)`. On `ViewRecord`, visible whenever `filled($record?->refund_cash_source)`. |
| `cash_shift_id` | Read-only `TextInput`, disabled, `dehydrated(false)`, placeholder `__('cash_shift.no_linked_shift')`, displays `CashShift::displayLabel()`. Visible **only** on finalized `ViewRecord`. Includes external link suffix action (`view_cash_shift`) when user has `view_cash_shift`. |
| `return_reason` | `Textarea`, required, `rows(1)`. |
| `notes` | `Textarea`, optional, `rows(1)`. |

#### Section 2 — Main Invoice Items (Visible When `filled(original_invoice_id)`)

- **Header Action `add_all_items` ("Return All Items"):** Hidden on `ViewRecord`. Loads all original invoice lines with `getRemainingReturnableQuantity() > 0` at `quantity = $maxReturnable`, keyed `'item_'.$originalItem->id`.
- **`product_search` Select:** Hidden on `ViewRecord`. HTML option labels show `[Product Name] [Barcodes] [Max: N]`. On select, clears itself, blocks `maxReturnable <= 0` or duplicates (warning toast + `SoundType::Error`), otherwise adds the item at **`quantity = 1`** (see known note `R8c`) + `SoundType::ScanAdd`.
- **`items` Repeater:** `addable(false)`, `reorderable(false)`, `cloneable(false)`, `defaultItems(0)`, 12-column row:
  - Item label: badge of `product_name` + barcode badges.
  - `mutateRelationshipDataBeforeFillUsing()`: hydrates `product_name`, `barcodes`, and live `max_returnable = getRemainingReturnableQuantity($record->id)`.
  - Hidden fields: `original_item_id`, `product_variant_id`, `purchase_price`, `max_returnable` (`dehydrated(false)`), `unit_discount_amount`, `unit_prorated_global_discount`, `unit_price`.
  - `quantity` (`col 2`): numeric, required, `min:0.001`, `step('any')`, `maxValue(max_returnable)`, HTML custom validity message, `live(debounce: 1000)`, **auto-clamps inputs `> max_returnable` down to `max_returnable` with a warning toast**, hint `Max: N`.
  - `effective_unit_refund` (`col 5`): numeric, required, currency prefix, pricing-breakdown helper text (`price - unit_disc - global_disc = net`), disabled unless `override_sale_return_refund_amount`, `dehydrated()`, `live(debounce: 1000)`.
  - `item_refund_total` (`col 3`): numeric, currency prefix, disabled, `dehydrated()`, default `0.0`.
  - `notes` (`col 2`): `Textarea`, `rows(1)`.
  - Delete action triggers `calcTotalAmount()`.

#### Section 3 — Extra Items (Visible When `filled(original_invoice_id)`)

- **`extraItems` Repeater (5 columns, `defaultItems(0)`):**
  - `invoice_extra_item_preset_id`: searchable `Select`, `dehydrated(false)`, live, options from `InvoiceExtraItemPreset::query()->forSaleReturn()`. Populates `name`, `action_type`, `amount` and recalculates totals.
  - `name`: `TextInput`, required.
  - `action_type`: `Select(ExtraItemActionType::class)`, required, live.
  - `amount`: `TextInput`, numeric, `minValue(0)`, required, currency prefix, `live(debounce: 1000)`.
  - `notes`: `Textarea`, `rows(1)`, `maxLength(255)`.
  - Delete action triggers `calcTotalAmount()`.

#### Section 4 — Summary (3 Columns)

- `items_refund_total`: disabled, dehydrated, `minValue(0)`, default `0.0`.
- `extra_items_total`: disabled, dehydrated, default `0.0`.
- `total_refund_amount`: disabled, dehydrated, **`minValue(0)`**, default `0.0`, bold `text-xl`.

### 9.3 Pages & Lifecycle Hooks

| Page | Actions & Key Lifecycle Behavior |
| :--- | :--- |
| **`CreateSaleReturnInvoice`** | Form actions: `createAndFinalize` (uses `SavesAndFinalizesDocument`, plain `__('sale_return.finalize_confirm_body')`, `->authorize(['create_sale_return', 'finalize_sale_return'])`), `save_as_draft`, `cancel`. `mutateFormDataBeforeCreate()` sets `created_by`, `return_number` (`SequenceService::next(SaleReturn)`), clears `refund_cash_source` if non-cash or no open shift. `afterValidate()` strips `qty <= 0` rows and allows extra-items-only (halts if both empty). `afterCreate()` calls `recalculateReturnTotals()`, optionally authorizes & runs `finalizeReturn()`, resets `$this->record = null;` via `beforeDocumentOperationRollback()` before `$this->halt(true)` on **any** error (with unified failure logging), redirects to `view`. Listens to `cash-shift-updated`. |
| **`EditSaleReturnInvoice`** | `mount()` aborts `403` on finalized records. Header actions: `finalize` (uses `SavesAndFinalizesDocument` + dynamic `finalizeModalDescription()` amber warning) and `delete` (`delete_sale_return`). `mutateFormDataBeforeSave()` clears `refund_cash_source` **only** when non-cash. `afterValidate()` same as Create. `afterSave()` calls `recalculateReturnTotals()`, optionally authorizes & runs `finalizeReturn()`, halts with `$this->halt(true)` on error, redirects to `view`. Listens to `cash-shift-updated`. |
| **`ViewSaleReturnInvoice`** | `resolveRecord()` eager-loads `cashShift.user`. Header actions: Draft-only `finalize` (dynamic `finalizeModalDescription()` + `FinalizeDocumentAction` + `refreshFormData()`), `print_thermal` (opens new tab), Draft-only `edit`, Draft-only `delete`. |
| **`ListSaleReturnInvoices`** | Standard header `CreateAction`. |

### 9.4 Table (`SaleReturnInvoicesTable`)

- **Eager Loading:** `['originalInvoice', 'customer', 'createdBy', 'finalizedBy', 'store', 'cashShift.user']`.
- **All 16 Columns:**
  1. `return_number` (searchable, copyable, sortable)
  2. `originalInvoice.invoice_number` (searchable, copyable, sortable)
  3. `customer.name` (`Walk-In` placeholder, searchable, copyable, sortable)
  4. `status` (badge)
  5. `refund_method` (badge, `—` placeholder, sortable)
  6. `refund_cash_source` (badge, `—` placeholder, `emptyTooltip()` explaining not tracked when finalized Cash return has `null` source, sortable, toggleable)
  7. `cash_shift_id` (info badge, `displayLabel()`, `__('cash_shift.no_linked_shift')` placeholder, clickable link to `CashShiftResource` if `view_cash_shift`, sortable, **toggleable hidden by default**)
  8. `total_refund_amount` (danger badge, 2 decimals, currency prefix, sortable)
  9. `items_refund_total` (danger badge, toggleable hidden by default)
  10. `extra_items_total` (danger if `< 0` else success badge, toggleable hidden by default)
  11. `returned_at` (date, sortable)
  12. `finalized_at` (dateTime, toggleable hidden by default)
  13. `finalizedBy.name` (sortable, toggleable hidden by default)
  14. `createdBy.name` (sortable)
  15. `created_at` (dateTime, sortable)
  16. `updated_at` (dateTime, toggleable hidden by default)
- **All 14 Modal Filters (4-column layout):** `store_id` (company-level), `return_number`, `original_invoice_number`, `customer_id`, `product_barcode`, `product_name`, `status` (multiple), `refund_method` (multiple), `refund_cash_source` (multiple), `created_by` (multiple), `finalized_by` (multiple), `customer_phone`, `total_refund_amount` (`min_amount`/`max_amount`), `created_at` (`created_from`/`created_until`).
- **Record Actions (`ActionGroup`):** `finalize` (draft only, `FinalizeDocumentAction` + dynamic `finalizeModalDescription()` using base `__('sale_return.finalize_confirmation')`), `View`, `print_thermal`, `Edit` (draft only), `Delete` (draft only).
- **Bulk Actions:** `toolbarActions` renders `DeleteBulkAction`, which is blocked by `SaleReturnInvoiceResource::canDeleteAny() => false`.

---

## 10. Thermal Return Receipt Printing

- **Route:** `GET /print/invoice/sale_return/{id}` (named `invoice.print`), middleware `['auth', ApplyTenantScopes::class]`.
- **Controller:** `App\Http\Controllers\PrintInvoiceController` authorizes `Gate::authorize('view_sale_return')` and eager-loads `['store', 'items.variant.product', 'createdBy', 'extraItems', 'customer', 'originalInvoice']`.
- **Templates:** `resources/views/print/layouts/thermal-receipt.blade.php` + `resources/views/print/thermal/return.blade.php` (shared with `PurchaseReturn`, branched via `$type === InvoiceType::SaleReturn->value`).
- **Receipt Contents (80mm, RTL/LTR aware, auto `window.print()` on `load`):**
  - Store name, `receipt_header`, document title, and `*** DRAFT ***` disclaimer banner if `isDraft()`.
  - `return_number`, `original_invoice_number`, `created_at`, `cashier`, optional `customer` (omitted for Walk-In), optional `refund_method` label (guarded against `null` and `PurchaseReturn`), and `return_reason`.
  - 3-column item table: `effective_unit_refund` (2 dp), `quantity`, `item_refund_total`.
  - Optional Extra Items section showing `name`, `notes`, and `signed_amount`.
  - Totals: `items_refund_total`, optional `extra_items_total` (when `!= 0`), and bold `total_refund_amount`.
  - Store `receipt_footer`.

---

## 11. Concurrency, Locking Order, Idempotency & Inventory Restocking

### 11.1 Canonical Lock Order (`DB::transaction(..., attempts: 3)`)

```text
1. cash_shifts           (finalizer's open shift in return.store_id — lockForUpdate())
2. sale_return_invoices  (target return record — lockForUpdate())
3. sale_invoices         (original invoice record — lockForUpdate(), serializes concurrent partial returns)
4. product_variants      (inside InventoryService::recordMovement() — lockForUpdate())
```

Matches `PosCheckoutService::checkout()`, `SaleInvoiceService::finalize()`, and `CashShiftService::closeShift()`, eliminating deadlock cycles.

### 11.2 Idempotency, Ledger & Referential Integrity

- **Idempotency:** `if ($return->isFinalized()) { return; }` executes inside the locked transaction **before** shift, method, or quota checks — duplicate clicks exit silently.
- **Inventory Restocking:** `InventoryService::make()->recordMovement(variant: $variant, type: MovementType::SaleReturn, quantity: (float) $item->quantity, notes: "SR #{$return->return_number}", reference: $return)` writes an immutable `MovementDirection::In` ledger row and atomically increments `product_variants.quantity`.
- **Database Delete Guards:** `restrictOnDelete()` on `sale_return_invoices.original_invoice_id`, `sale_return_invoice_items.product_variant_id`, and `sale_return_invoice_items.original_item_id`.
- **Octane Safety:** `SaleReturnInvoiceForm::getCachedOriginalInvoice()` caches per request on `request()->attributes` keyed by `'cached_returnable_invoice_'.(Auth::id() ?? 0).'_'.$invoiceId` (never a static array).

---

## 12. Edge-Case & Corner-Case Resolution Matrix

| # | Scenario | Live System Behavior |
| :---: | :--- | :--- |
| 1 | Walk-in customer return (`customer_id = null`) | Fully allowed; `customer_id` is nullable, UI shows Walk-In placeholder, receipt omits customer line. |
| 2 | Multi-stage partial returns against one invoice | Each finalized return deducts from quota; parent flips `none` → `partially_returned` → `fully_returned`. |
| 3 | Two concurrent returns for the last remaining unit | Pessimistic lock on `original_invoice_id` serializes them; first succeeds, second fails with `exceeds_returnable_quantity_for_item`. |
| 4 | Multiple Draft returns referencing the same original invoice | Allowed while Draft (only Finalized returns consume quota); enforced at `finalizeReturn()`. |
| 5 | Extra-items-only return (0 line items, ≥1 extra item) | Allowed; zero-item original invoice never flips falsely to `FullyReturned`. |
| 6 | Repeater row submitted with `quantity <= 0` | Stripped in `afterValidate()` before checking empty return. |
| 7 | Extra-item subtraction exceeds `items_refund_total` | Blocked on form via `minValue(0)` + warning toast + `SoundType::Error`. |
| 8 | Addition expands subtraction budget (`100 + 50 - 120 = 30`) | Valid and allowed. |
| 9 | Exact zero total refund (`100 - 100 = 0`) | Valid and allowed. |
| 10 | `?original_invoice_id=` points to Draft or FullyReturned invoice | Ignored by `->returnable()`; finalizing against a Draft also throws `SaleReturnException::originalInvoiceNotFinalized()`. |
| 11 | Finalizing a Draft with `refund_method = null` | Throws `SaleReturnException::refundMethodRequired()`. |
| 12 | Cash Draft with saved `Drawer`/`StoreSafe` finalized with **no open shift** (`back_office_require_open_shift = false`) | Auto-cleared to `cash_shift_id = null` and `refund_cash_source = null`; amber warning callout shown in finalize modal. |
| 13 | Cash Draft with `refund_cash_source = null` finalized **with an open shift** | Blocked by `CashShiftException::cashSourceRequiredForOpenShift()`. |
| 14 | Direct URL navigation to `/edit` of a Finalized return | `EditSaleReturnInvoice::mount()` aborts with `403 Forbidden`. |
| 15 | Return line variant belongs to another store | Throws `\RuntimeException` before any stock movement. |
| 16 | Create & Finalize fails after inserting Draft | Sets `$this->record = null; $this->halt(true);` to roll back DB and prevent Livewire 404 rehydration error. |

---

## 13. Intentional Product Decisions & Known Implementation Nuances

### Intentional Decisions (Not Bugs — Do Not Change Without Approval)

- **R1:** Sale Returns are **not** capped by current physical stock (goods are returning *into* store inventory, unlike Purchase Returns).
- **R2:** Global invoice discount is prorated by each line's **post-line-discount weight**; original `shipping_cost` and `extra_items` are excluded from automatic proration (handle explicitly via return extra items).
- **R3:** Extra-items-only returns are intentionally allowed (e.g., standalone fee or credit adjustments).
- **R4:** Negative `total_refund_amount` is intentionally blocked on the UI form (`minValue(0)`), unlike Sale Invoices which clamp to `0.00`; exact `0.00` is allowed.
- **R5:** `override_sale_return_refund_amount` is intentionally restricted to `company_admin` by default.
- **R6:** All Sale Returns (including POS `F9` launches) follow `back_office_require_open_shift` and D2 no-shift cash source clearing (see `cash_shift_rules.md`).
- **R7:** `EditSaleReturnInvoice` intentionally preserves a Draft's `refund_cash_source` when edited without an open shift (clearing only on non-cash switch or on finalization without a shift).

### Known Technical Notes from Live Code (Documented Accurately)

- **R8a (`recalculateReturnTotals` negative total):** The service method computes `round($itemsRefundTotal + $extraItemsTotal, 2)` without clamping or throwing on negative values; negative-total blocking lives solely on `SaleReturnInvoiceForm` (`minValue(0)`).
- **R8b (Refund override enforcement layer):** `recalculateReturnTotals()` trusts persisted `effective_unit_refund` so authorized overrides persist; `override_sale_return_refund_amount` is enforced at the Filament form layer (`disabled`).
- **R8c (Single-item add default qty):** `SaleReturnInvoiceForm::addOriginalItemToReturn()` defaults newly added single items to `'quantity' => 1` even if `0 < $maxReturnable < 1` (e.g., fractional remainder `0.5`); `add_all_items` initializes `'quantity' => $maxReturnable`.
- **R8d (Repeater N+1 TODO):** `SaleReturnInvoiceForm` `mutateRelationshipDataBeforeFillUsing()` has an existing `// todo` noting N+1 variant & `originalItem` queries on Edit/View load.
- **R8e (Table defaults & bulk delete):** `SaleReturnInvoicesTable` does not declare an explicit `->defaultSort(...)`, and includes `DeleteBulkAction` in `toolbarActions` which is gated off by `SaleReturnInvoiceResource::canDeleteAny() => false`.

---

## 14. Application Layer File Map

| Layer | File Path | Responsibility |
| :--- | :--- | :--- |
| Service | `app/Services/SaleInvoiceService.php` | `calculateRefundBreakdown()`, `recalculateReturnTotals()`, `finalizeReturn()`, `resolveReturnCashSource()`, `syncInvoiceReturnStatus()`, `validateReturnLineQuantity()` |
| Service | `app/Services/InventoryService.php` | Atomic `MovementType::SaleReturn` (`In`) ledger restocking |
| Service | `app/Services/SequenceService.php` | Race-safe `SR-YYYY-XXXXXX` numbering |
| Service | `app/Services/CashShiftService.php` | Open-shift lookup & `back_office_require_open_shift` guard |
| Model | `app/Models/SaleReturnInvoice.php` | Return header, casts, scopes, relations |
| Model | `app/Models/SaleReturnInvoiceItem.php` | Return line item, `lineTotalDiscount` accessor |
| Model | `app/Models/SaleReturnExtraItem.php` | Extra adjustment item, `signed_amount` accessor |
| Model | `app/Models/SaleInvoiceItem.php` | `getFinalizedReturnedQuantity()`, `getInvoiceReturnableQuantity()`, `getRemainingReturnableQuantity()` |
| Enum | `app/Enums/SaleReturnStatus.php` | `Draft` / `Finalized` enum with label & color |
| Enum | `app/Enums/CashSource.php` | `Drawer` / `StoreSafe` enum |
| Exception | `app/Exceptions/SaleReturnException.php` | `refundMethodRequired()`, `originalInvoiceNotFinalized()` |
| Action | `app/Filament/Actions/FinalizeDocumentAction.php` | Shared Table/View finalize action with `Context::add()` + `report($e)` & `Halt(true)` rollback *(see `document_lifecycle_and_finalization_rules.md`)* |
| Traits | `app/Filament/Concerns/SavesAndFinalizesDocument.php` & `HandlesDocumentOperationFailures.php` | Pre-modal validation, atomic save/finalize, `$shouldFinalize` reset & rollback handling |
| Resource | `app/Filament/Resources/SaleReturnInvoices/SaleReturnInvoiceResource.php` | Permissions, nav badge, page routing |
| Form | `app/Filament/Resources/SaleReturnInvoices/Schemas/SaleReturnInvoiceForm.php` | Lookup, proration hydration, repeater, extra items, summary, `finalizeModalDescription()` |
| Table | `app/Filament/Resources/SaleReturnInvoices/Tables/SaleReturnInvoicesTable.php` | 16 columns, 14 modal filters, `ActionGroup` |
| Pages | `app/Filament/Resources/SaleReturnInvoices/Pages/` | `Create`, `Edit`, `View`, `List` pages |
| Relation Mgr | `app/Filament/Resources/CashShifts/RelationManagers/SaleReturnInvoicesRelationManager.php` | Shift-linked returns tab inside `ViewCashShift` |
| Print | `app/Http/Controllers/PrintInvoiceController.php` & `resources/views/print/thermal/return.blade.php` | Authorized 80mm thermal return receipt |
| RBAC | `config/company_permissions.php` & `config/company_standard_roles.php` | Permission registry & default role grants |
| Migrations | `database/migrations/2026_05_30_150921_*` .. `2026_12_22_001221_*` | Schema, sequence enum, rename, shift columns & indexes |

---

## 15. Test Suite Coverage Map

| Test File | Scope Covered |
| :--- | :--- |
| `tests/Feature/SaleReturnServiceTest.php` | Return lifecycle, restocking, parent `return_status` sync, quotas |
| `tests/Feature/Services/SaleReturnServiceTest.php` | Prorated global-discount refund math & edge cases |
| `tests/Feature/Services/SaleReturnServiceConcurrencyTest.php` | Concurrent partial/full returns serialized by `original_invoice_id` lock |
| `tests/Feature/Services/RecalculateReturnTotalsTest.php` | `recalculateReturnTotals()` with items & extra items |
| `tests/Feature/SaleReturnCashShiftIntegrationTest.php` | 2×2 store shift matrix, D2 clearing, N10 guard, N6 cross-user drafts, idempotency |
| `tests/Feature/Filament/SaleReturnInvoiceResourceTest.php` | Form defaults/visibility, `#[Locked]` `$shouldFinalize`, amber modal callout, `?original_invoice_id=` draft filter, walk-in returns |
| `tests/Feature/Filament/SaleReturnNegativeTotalValidationTest.php` | Single/combined negative subtractions blocked, exact `0.00` allowed, addition-expanded budget allowed |
| `tests/Feature/PosTerminalReturnTest.php` | POS `F9` returnable invoice lookup & recent invoices RPCs |
| `tests/Feature/Invoices/PrintInvoiceAuthorizationTest.php` | Thermal return receipt auth & tenant isolation |

---

## 16. End-to-End Developer Reproduction Checklist

1. Create migrations & models for `sale_return_invoices`, `sale_return_invoice_items`, `sale_return_extra_items`, plus the `sale_return` sequence enum entry with all FKs (`restrictOnDelete()` where specified) and compound indexes (Section 2).
2. Implement `SaleReturnStatus`, `CashSource`, `SaleReturnException`, and reuse `PaymentMethod`, `ExtraItemActionType`, `SaleInvoiceReturnStatus`, and `MovementType::SaleReturn` (Section 3).
3. Implement `calculateRefundBreakdown()`, `recalculateReturnTotals()`, `finalizeReturn()`, `resolveReturnCashSource()`, `syncInvoiceReturnStatus()`, and `validateReturnLineQuantity()` honoring the canonical lock order and idempotency guard (Sections 4–7 & 11).
4. Register all 8 `sale_return` permissions and exact default role grants, restricting `override_sale_return_refund_amount` to `company_admin` (Section 8).
5. Build `SaleReturnInvoiceResource`, `SaleReturnInvoiceForm` (4 sections, live proration, auto-clamp qty, `minValue(0)` negative-total check, dynamic amber no-shift warning), `SaleReturnInvoicesTable` (16 columns, 14 filters), and the 4 pages with `SavesAndFinalizesDocument` and `FinalizeDocumentAction` (Section 9).
6. Wire `cash-shift-updated` listeners on Create & Edit pages plus the `SaleReturnInvoicesRelationManager` tab inside `CashShiftResource`.
7. Add the `sale_return` thermal receipt branch in `PrintInvoiceController` and `print/thermal/return.blade.php` (Section 10).
8. Verify every edge case in Section 12 using the 9 PHPUnit suites mapped in Section 15.
