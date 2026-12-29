# Sale Invoice & POS Terminal — Complete Domain Rules, Architecture & Calculation Reference

> **Last Updated:** 2026-12-22
>
> **Purpose:** This document is the **single source of truth** for both **Back-Office Sale Invoices** (`SaleInvoiceResource`) and the **POS Terminal** (`PosTerminal` at `/app/pos`). A developer reading only this document — without seeing the codebase — should be able to reproduce every database table, backed enum, DTO contract, financial formula, validation rule, RBAC boundary, Livewire/Alpine state split, RPC contract, held-cart workflow, checkout flow, sound engine, thermal receipt print flow, back-office Filament lifecycle, concurrency lock order, and intentional product decision.
>
> **Authority:** Every schema column, index, enum backing value, permission string, formula, DTO rule, RPC method, keyboard shortcut, and edge case in this document has been verified directly against the **live implemented codebase** (replacing the legacy `2026-09-15` pre-POS client-side calculation draft).
>
> **Related Documentation:** For full Cash Shift lifecycle, drawer movements, blind close, variance formulas, dual store shift keys (`pos_require_open_shift` vs. `back_office_require_open_shift`), and Sale Return refund rules, see [`cash_shift_rules.md`](./cash_shift_rules.md).
>
> **For Future Developers & Fresh AI Sessions:** Read Section 16 before auditing, modifying, or questioning business logic. Intentional decisions (`S1`–`S9`) are **not bugs** and must not be changed without explicit product-owner approval.

---

## Table of Contents

1. [Feature Overview, Channels & Lifecycle](#1-feature-overview-channels--lifecycle)
2. [Database Schema, Models & Indexes](#2-database-schema-models--indexes)
3. [Backed Enums, Checkout DTOs & Domain Exceptions](#3-backed-enums-checkout-dtos--domain-exceptions)
4. [Pricing, Line-Item Calculations & Validation Rules (L-1 to L-6)](#4-pricing-line-item-calculations--validation-rules-l-1-to-l-6)
5. [Invoice-Level Aggregation, Global Discount & Basket Floor (G-1 to G-3)](#5-invoice-level-aggregation-global-discount--basket-floor-g-1-to-g-3)
6. [Extra Items, Shipping Cost & Grand Total Assembly (E-1, E-2)](#6-extra-items-shipping-cost--grand-total-assembly-e-1-e-2)
7. [Permissions, Roles & Multi-Tenant Scope Boundaries](#7-permissions-roles--multi-tenant-scope-boundaries)
8. [POS Terminal Architecture (Livewire, Alpine.js & RPC)](#8-pos-terminal-architecture-livewire-alpinejs--rpc)
9. [POS Checkout Settlement & Payment Flow](#9-pos-checkout-settlement--payment-flow)
10. [POS Held Carts / Draft Parking Lifecycle](#10-pos-held-carts--draft-parking-lifecycle)
11. [POS Keyboard Shortcuts, Audio Engine, Language Persistence & Thermal Printing](#11-pos-keyboard-shortcuts-audio-engine-language-persistence--thermal-printing)
12. [Back-Office Sale Invoice Resource (Filament v4 Lifecycle & UI)](#12-back-office-sale-invoice-resource-filament-v4-lifecycle--ui)
13. [Side-by-Side Comparison: POS Terminal vs. Back-Office Sale Invoice](#13-side-by-side-comparison-pos-terminal-vs-back-office-sale-invoice)
14. [Concurrency, Locking Order, Idempotency & Inventory Ledger](#14-concurrency-locking-order-idempotency--inventory-ledger)
15. [Edge-Case & Corner-Case Resolution Matrix](#15-edge-case--corner-case-resolution-matrix)
16. [Intentional Product Decisions & Known Implementation Nuances](#16-intentional-product-decisions--known-implementation-nuances)
17. [Application Layer File Map](#17-application-layer-file-map)
18. [Test Suite Coverage Map](#18-test-suite-coverage-map)
19. [End-to-End Developer Reproduction Checklist](#19-end-to-end-developer-reproduction-checklist)

---

## 1. Feature Overview, Channels & Lifecycle

### 1.1 Unified Engine, Two Sale Channels

Sale Invoices can be created and finalized through two entry points, distinguished by `SaleChannel`:

| Channel | Enum Value | Entry Point | Shift Enforcement Setting |
| :--- | :--- | :--- | :--- |
| **POS Terminal** | `SaleChannel::Pos` (`'pos'`) | `App\Filament\Pages\PosTerminal` (`/app/pos`) | `stores.pos_require_open_shift` |
| **Back-Office** | `SaleChannel::BackOffice` (`'back_office'`) | `SaleInvoiceResource` (Create, Edit, View, Table) | `stores.back_office_require_open_shift` |

Both channels converge on the exact same authoritative backend services:

- **`SaleInvoiceService`** — recalculates prices, discounts, extra items, totals, validates business rules, finalizes invoices, and deducts inventory.
- **`InventoryService`** — writes immutable `inventory_movements` (`MovementType::Sale`, `MovementDirection::Out`) and atomically updates `product_variants.quantity` under `lockForUpdate()`.
- **`SequenceService`** — issues race-condition-safe sequential invoice numbers (`SI-YYYY-XXXXXX`) per company under `lockForUpdate()`.
- **`CashShiftService`** — enforces the channel's open-shift setting and attaches `cash_shift_id` when applicable.

Client-side calculations (Alpine.js in POS and reactive Livewire closures in Back-Office) exist purely for **instant cashier/user feedback**. The server **always** re-validates and re-calculates everything independently from authoritative database prices before persisting or finalizing.

### 1.2 End-to-End Lifecycle Diagram

```text
+======================================================================================+
|                           CHANNEL A: POS TERMINAL (/app/pos)                         |
+======================================================================================+
  Active Cart (100% Alpine.js client state; no DB writes while scanning/editing)
         |
         +---> [Hold Cart (F8)]  (NO open shift required; NO stock deducted)
         |          |
         |          v
         |     PosCheckoutService::holdCart()
         |       - Validates stock availability under lockForUpdate()
         |       - Creates/updates Draft (SI-YYYY-XXXXXX) + optional hold_reference
         |       - Runs SaleInvoiceService::recalculateTotals()
         |          |
         |          +---> [Held Carts List (F6 / Alt+H)]
         |                   - Search by hold_reference / invoice_number / customer / item
         |                   - [Resume] -> live stock/price rehydration (conflict modal if cart non-empty)
         |                   - [Discard] -> deletes Draft (requires delete_sale_invoice)
         |
         +---> [Pay Now -> Checkout Modal]
                    - Choose Cash (tendered/change calculator) or Card / Mobile Wallet / InstaPay
                    - Checks pos_require_open_shift (blocks & prompts Open Shift if closed)
                    |
                    v
               PosCheckoutService::checkout()  [DB::transaction, attempts: 3]
                 1. CashShiftService::resolveActiveShiftForCheckout(SaleChannel::Pos)
                 2. saveDraftInvoice() (creates/updates Draft, locks variants, checks stock)
                 3. SaleInvoiceService::recalculateTotals() (server-authoritative totals)
                 4. SaleInvoiceService::finalize(SaleChannel::Pos) (deducts stock, locks Finalized)
                    |
                    v
               Payment Success Modal + Silent 80mm Thermal Receipt Print (hidden iframe)


+======================================================================================+
|                    CHANNEL B: BACK-OFFICE (SaleInvoiceResource)                      |
+======================================================================================+
  [Create Sale Invoice]
         |
         +---> [Save as Draft] (NO open shift required; NO stock deducted)
         |          - mutateFormDataBeforeCreate(): sets created_by + SequenceService::next()
         |          - afterValidate(): strips qty <= 0 rows; allows extra-items-only
         |          - afterCreate(): SaleInvoiceService::recalculateTotals()
         |          |
         |          +---> [Edit Draft]  (store_id locked; draft prices warning banner)
         |          +---> [Delete Draft] (requires delete_sale_invoice; hard delete allowed on Drafts only)
         |          +---> [Finalize from Edit / View / Table]
         |
         +---> [Create & Finalize] (validates form BEFORE opening confirmation modal)
                    |
                    v
               SaleInvoiceService::finalize(SaleChannel::BackOffice)  [DB::transaction, attempts: 3]
                 1. Locks finalizer's open CashShift (if any)
                 2. Locks SaleInvoice row; exits early if already Finalized (idempotent)
                 3. Enforces back_office_require_open_shift
                 4. Validates store boundary per variant & deducts stock (MovementType::Sale)
                 5. Sets status = finalized, finalized_at, finalized_by, cash_shift_id


+======================================================================================+
|                     IMMUTABLE FINALIZED INVOICE (BOTH CHANNELS)                      |
+======================================================================================+
  - Read-only forever (no edit, no delete, no bulk delete)
  - Thermal receipt printable via GET /print/invoice/sale_invoice/{id}
  - Returnable via Sale Return (tracks return_status: none -> partially_returned -> fully_returned)
```

### 1.3 Explicitly Out of Scope / Postponed in v1

- **Tax calculation:** `tax_rate` and `tax_amount` columns exist in the schema and service code, but tax is explicitly postponed (`tax_rate = 0.0`, `tax_amount = 0.00` everywhere).
- **Split payment:** Previously existed in the initial `sale_invoices.payment_method` ENUM; removed when migrating `payment_method` to `VARCHAR(30)`. Shown as a disabled **"Coming Soon"** card in the POS Checkout modal and deferred to the future Advanced Payments Plan.
- **Physical cash register / multi-cashier shared drawer hardware:** Deferred to v2 (documented in `cash_shift_rules.md`).
- **Hardware barcode scanner `<30ms` burst interceptor:** Documented as a future optimization `TODO` inside `PosTerminal::paginatedVariants()`.

---

## 2. Database Schema, Models & Indexes

### 2.1 `sale_invoices` Table (`App\Models\SaleInvoice`)

Traits: `BelongsToCompany`, `BelongsToStore`, `HasFactory`.

| Column | SQL Type / Precision | Nullable / Default | Eloquent Cast / Enum | Notes |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `BIGINT UNSIGNED` PK | NOT NULL, auto-inc | `int` | Primary key |
| `company_id` | `BIGINT UNSIGNED` FK | NOT NULL | `int` | FK → `companies.id` (`cascadeOnDelete`) |
| `store_id` | `BIGINT UNSIGNED` FK | NOT NULL | `int` | FK → `stores.id` (`cascadeOnDelete`) |
| `cash_shift_id` | `BIGINT UNSIGNED` FK | NULL | `int\|null` | FK → `cash_shifts.id` (`nullOnDelete`); attached on finalize |
| `customer_id` | `BIGINT UNSIGNED` FK | NULL | `int\|null` | FK → `customers.id` (`nullOnDelete`); `null` = Walk-In Customer |
| `invoice_number` | `VARCHAR(50)` | NOT NULL | `string` | Unique per company; format `SI-YYYY-XXXXXX` |
| `hold_reference` | `VARCHAR(255)` | NULL | `string\|null` | Optional cashier label for held/parked carts |
| `status` | `ENUM('draft', 'finalized')` | NOT NULL, `'draft'` | `SaleInvoiceStatus` | Immutable once `'finalized'` |
| `return_status` | `ENUM('none', 'partially_returned', 'fully_returned')` | NOT NULL, `'none'` | `SaleInvoiceReturnStatus` | Synced by `SaleInvoiceService::syncInvoiceReturnStatus()` |
| `payment_method` | `VARCHAR(30)` | NULL | `PaymentMethod` | Migrated from old ENUM; evolving channel values |
| `shipping_destination_id` | `BIGINT UNSIGNED` FK | NULL | `int\|null` | FK → `shipping_destinations.id` (`nullOnDelete`) |
| `shipping_cost` | `DECIMAL(12,2)` | NOT NULL, `0.00` | `decimal:2` | Added on top of `total_before_tax`; always `>= 0` |
| `shipping_address` | `TEXT` | NULL | `string\|null` | Defaults to destination name on selection; editable |
| `subtotal` | `DECIMAL(12,2)` | NOT NULL, `0.00` | `decimal:2` | Gross sum of line `subtotal` BEFORE any discounts |
| `discount_type` | `ENUM('fixed', 'percentage')` | NULL | `DiscountType` | Global invoice-level discount mode |
| `discount_amount` | `DECIMAL(12,4)` | NULL | `decimal:2` | Raw value entered for global discount (note DB is `12,4`, model casts `decimal:2`) |
| `global_discount_amount` | `DECIMAL(12,2)` | NOT NULL, `0.00` | `decimal:2` | Computed monetary value of global discount |
| `grand_total_discount` | `DECIMAL(12,2)` | NOT NULL, `0.00` | `decimal:2` | `SUM(item.line_total_discount) + global_discount_amount` |
| `extra_items_total` | `DECIMAL(12,2)` | NOT NULL, `0.00` | `decimal:2` | Net signed sum of `sale_invoice_extra_items` (can be negative) |
| `total_before_tax` | `DECIMAL(12,2)` | NOT NULL, `0.00` | `decimal:2` | `SUM(item.line_total) - global_discount_amount` |
| `total_tax_amount` | `DECIMAL(12,2)` | NOT NULL, `0.00` | `decimal:2` | Sum of line `tax_amount` (currently always `0.00`) |
| `total_amount` | `DECIMAL(12,2)` | NOT NULL, `0.00` | `decimal:2` | Final payable grand total, floored at `0.00` |
| `notes` | `TEXT` | NULL | `string\|null` | POS sets `__('pos.created_via_terminal')` on creation |
| `finalized_at` | `TIMESTAMP` | NULL | `datetime` | Exact timestamp when finalized |
| `finalized_by` | `BIGINT UNSIGNED` FK | NULL | `int\|null` | FK → `users.id` (`nullOnDelete`) |
| `created_by` | `BIGINT UNSIGNED` FK | NULL | `int\|null` | FK → `users.id` (`nullOnDelete`) |
| `created_at` / `updated_at` | `TIMESTAMP` | NULL | `datetime` | Standard Laravel timestamps |

#### Indexes on `sale_invoices`

| Index Name / Columns | Type | Purpose |
| :--- | :--- | :--- |
| `('company_id', 'invoice_number')` | **UNIQUE** | Per-company unique invoice numbers |
| `('company_id', 'status')` | Index | Draft badge count & status filtering |
| `('store_id', 'created_at')` | Index | Default table sorting scoped by store |
| `('hold_reference')` | Index | Held-cart lookup by cashier label |
| `sale_invoices_store_status_created_idx` `('store_id', 'status', 'created_at')` | Compound | Fast store-level held/draft list queries |
| `('payment_method')` | Index | Payment-method filtering |
| `sale_invoices_shift_status_payment_idx` `('cash_shift_id', 'status', 'payment_method')` | Compound | Shift breakdown `GROUP BY` aggregation |

#### Relationships & Query Scopes on `SaleInvoice`

- **Relations:** `createdBy()`, `finalizedBy()` (both `->withoutGlobalScopes()`), `customer()`, `cashShift()`, `shippingDestination()`, `items()`, `extraItems()`, `saleReturns()`.
- **Instance Helpers:** `isFinalized()`, `isDraft()`, `isFullyReturned()`, `isPartiallyReturned()`, `isFullyOrPartiallyReturned()`, `calculateExtraItemsTotal()`, `subtotalsAfterItemDiscountSum()`.
- **Query Scopes (`#[Scope]`):**
  - `finalized()` — `status = SaleInvoiceStatus::Finalized`
  - `draft()` — `status = SaleInvoiceStatus::Draft`
  - `heldForStore(int $storeId)` — `store_id = $storeId`, `draft()`, `latest()`
  - `returnable()` — `finalized()` AND `return_status != FullyReturned`
  - `fullyReturned()` — `return_status = FullyReturned`
  - `partiallyReturned()` — `return_status = PartiallyReturned`
  - `hasNotes()` — `notes IS NOT NULL AND notes != ''`
  - `withoutNotes()` — `notes IS NULL OR notes = ''`
  - `filterByCashShift(int $cashShiftId)` — `cash_shift_id = $cashShiftId`

---

### 2.2 `sale_invoice_items` Table (`App\Models\SaleInvoiceItem`)

| Column | SQL Type / Precision | Nullable / Default | Eloquent Cast / Enum | Notes |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `BIGINT UNSIGNED` PK | NOT NULL, auto-inc | `int` | Primary key |
| `sale_invoice_id` | `BIGINT UNSIGNED` FK | NOT NULL | `int` | FK → `sale_invoices.id` (`cascadeOnDelete`) |
| `product_variant_id` | `BIGINT UNSIGNED` FK | NOT NULL | `int` | FK → `product_variants.id` (`cascadeOnDelete`) |
| `price_type` | `ENUM('retail', 'wholesale')` | NOT NULL, `'retail'` | `PriceType` | Selected selling tier |
| `quantity` | `DECIMAL(10,3)` | NOT NULL | `decimal:3` | Supports fractional units (e.g. `1.250`) |
| `unit_price` | `DECIMAL(12,4)` | NOT NULL | `decimal:4` | Authoritative base price overwritten by server |
| `purchase_price` | `DECIMAL(15,4)` | NULL | *(none)* | Cost snapshot; set by Back-Office `SaleInvoiceForm`, currently `null` via POS (see S10) |
| `discount_type` | `ENUM('fixed', 'percentage')` | NULL | `DiscountType` | Line-level discount mode |
| `unit_discount_amount` | `DECIMAL(12,4)` | NULL | `decimal:4` | Raw entered discount (fixed per-unit amount OR `%`) |
| `line_total_discount` | `DECIMAL(12,2)` | NOT NULL, `0.00` | `decimal:2` | Computed monetary discount for entire line |
| `subtotal` | `DECIMAL(12,2)` | NOT NULL | `decimal:2` | `unit_price × quantity` BEFORE item discount |
| `tax_rate` | `DECIMAL(5,2)` | NOT NULL, `0.00` | `decimal:2` | Postponed (always `0.00`) |
| `tax_amount` | `DECIMAL(12,2)` | NOT NULL, `0.00` | `decimal:2` | Postponed (always `0.00`) |
| `line_total` | `DECIMAL(12,2)` | NOT NULL | `decimal:2` | `subtotal - line_total_discount + tax_amount` |
| `notes` | `TEXT` | NULL | `string\|null` | Optional line note (`maxLength(255)` in Back-Office UI) |
| `created_at` / `updated_at` | `TIMESTAMP` | NULL | `datetime` | Standard Laravel timestamps |

#### Model Helpers & Accessors on `SaleInvoiceItem`

- `monetaryUnitDiscountAmount` (`Attribute`):
  - If `!discount_type` or `unit_discount_amount <= 0` → `0.0`
  - If `Fixed` → `round((float) unit_discount_amount, 2)`
  - If `Percentage` → `round((float) unit_price * ((float) unit_discount_amount / 100.0), 2)`
- `subtotalBeforeItemDiscount` (`Attribute`): `(float) unit_price * (float) quantity`
- `lineTotalDiscount()`: `min(monetary_unit_discount_amount * quantity, subtotalBeforeItemDiscount)`
- `subtotalAfterItemDiscount()`: `round((unit_price - monetary_unit_discount_amount) * quantity, 2)`
- Return-tracking helpers: `getFinalizedReturnedQuantity(?int $excludeReturnItemId = null)`, `getInvoiceReturnableQuantity(?int $excludeReturnItemId = null)`, `getRemainingReturnableQuantity(?int $excludeReturnItemId = null)` (delegates directly to `getInvoiceReturnableQuantity()` — sale returns are not capped by physical stock).

---

### 2.3 `sale_invoice_extra_items` Table (`App\Models\SaleInvoiceExtraItem`)

| Column | SQL Type / Precision | Nullable / Default | Eloquent Cast / Enum | Notes |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `BIGINT UNSIGNED` PK | NOT NULL, auto-inc | `int` | Primary key |
| `sale_invoice_id` | `BIGINT UNSIGNED` FK | NOT NULL | `int` | FK → `sale_invoices.id` (`cascadeOnDelete`) |
| `name` | `VARCHAR(255)` | NOT NULL | `string` | Label (e.g. `"Service fee"`, `"Coupon"`) |
| `action_type` | `ENUM('addition', 'subtraction')` | NOT NULL | `ExtraItemActionType` | Determines sign of `signed_amount` |
| `amount` | `DECIMAL(12,2)` | NOT NULL | `decimal:2` | Always stored positive |
| `notes` | `TEXT` | NULL | `string\|null` | Optional note |
| `created_at` / `updated_at` | `TIMESTAMP` | NULL | `datetime` | Standard Laravel timestamps |

> **Migration Note:** An earlier `is_refundable` boolean column was dropped by `2026_06_08_122348_drop_is_refundable_from_extra_items_tables.php`.
>
> **Computed Accessor:** `signed_amount` returns `+(float) $amount` for `Addition` and `-(float) $amount` for `Subtraction`.

---

### 2.4 Supporting Catalog & Configuration Tables Referenced by Sales / POS

#### `product_variants` (`App\Models\ProductVariant`)

> **Important Column Name Correction:** Earlier drafts used `is_retail_price_negotiable` / `is_wholesale_price_negotiable`. The **actual live columns** are `retail_is_price_negotiable` and `wholesale_is_price_negotiable`.

| Column | Cast / Type | Meaning |
| :--- | :--- | :--- |
| `retail_price` | `decimal:2` | Base retail selling price |
| `retail_is_price_negotiable` | `boolean` | If `false`, retail discounts are disabled & rejected |
| `min_retail_price` | `decimal:2` | Floor price when retail is negotiable |
| `purchase_price` | `decimal:2` | Cost price (snapshotted on Back-Office line items) |
| `wholesale_enabled` | `boolean` | If `false`, wholesale price type cannot be selected |
| `wholesale_price` | `decimal:2` | Base wholesale selling price |
| `wholesale_is_price_negotiable` | `boolean` | If `false`, wholesale discounts are disabled & rejected |
| `min_wholesale_price` | `decimal:2` | Floor price when wholesale is negotiable |
| `wholesale_qty_threshold` | `decimal:3` | Minimum qty required to use `wholesale` (checked when `wholesale_enabled && > 0`) |
| `quantity` | `decimal:3` | Cached stock level — **never mutate directly; use `InventoryService`** |
| `low_stock_threshold` | `decimal:3` | Low-stock alert trigger |
| `is_active` | `boolean` | Active flag filtered via `HasActiveScope` |

Key helper behavior on `ProductVariant`:
- `hasWholesaleQtyThreshold(): bool` → `$this->wholesale_enabled && $this->wholesale_qty_threshold > 0`
- `isPriceNegotiable(PriceType $priceType): bool` → returns `wholesale_is_price_negotiable` or `retail_is_price_negotiable`
- `getBasePrice(PriceType $priceType): float` → returns `wholesale_price` or `retail_price`
- `getMinimumAllowedPrice(PriceType $priceType): float` → **returns `getBasePrice($priceType)` automatically when `!isPriceNegotiable($priceType)`**; otherwise returns `min_wholesale_price` or `min_retail_price`
- `full_qualified_name` (`Attribute`) → `"{$productName} - {$variantName}"`
- `getAllBarcodesAsArray()` / `getAllBarcodesAsString(string $separator = ', ')`
- Scopes: `whereNameLike()`, `fullNameSearch()` (matches variant OR parent product EN/AR names), `filterByCategory()`

#### `shipping_destinations` (`App\Models\ShippingDestination`)

| Column | Cast / Type | Notes |
| :--- | :--- | :--- |
| `company_id`, `store_id` | FK | Scoped per store & company |
| `name` | `string` | Destination name (also copied to `shipping_address` on selection) |
| `cost` | `decimal:2` | Default shipping fee |
| `is_active` | `boolean` | Filtered with `->active()` |

#### `invoice_extra_item_presets` (`App\Models\InvoiceExtraItemPreset`)

| Column | Cast / Type | Notes |
| :--- | :--- | :--- |
| `company_id`, `store_id` | FK | Scoped per store & company |
| `name` | `string` | Preset label |
| `action_type` | `ExtraItemActionType` | `addition` or `subtraction` |
| `amount` | `decimal:2` | Preset default amount |
| `invoice_type` | `InvoiceType` | Filtered via `->forSaleInvoice()` (`InvoiceType::SaleInvoice`) |
| `notes` | `string\|null` | Optional preset note |
| `is_active` | `boolean` | Filtered with `->active()` |

#### `sequences` (`App\Models\Sequence` / `App\Services\SequenceService`)

- Keyed by `(company_id, type = SequenceType::SaleInvoice)` under `lockForUpdate()`.
- Asserts `DB::transactionLevel() > 0` (throws `\RuntimeException` if called outside a transaction).
- Increments `last_number` and formats as **`SI-{YEAR}-{6-digit zero-padded}`** (e.g., `SI-2026-000065`).

---

## 3. Backed Enums, Checkout DTOs & Domain Exceptions

### 3.1 Backed Enums

Backing values stored in the database are **immutable storage keys**. Change display labels only via translation files (`lang/en/`, `lang/ar/`).

| Enum Class | Cases & Immutable Backing Values | Filament `HasColor` | DB Column Type |
| :--- | :--- | :--- | :--- |
| `PaymentMethod` | `Cash = 'cash'`, `Card = 'card'`, `MobileWallet = 'mobile_wallet'`, `Instapay = 'instapay'` | `Cash`: `success`, `Card`: `info`, `MobileWallet`: `warning`, `Instapay`: `primary` | `VARCHAR(30)` (indexed) |
| `PriceType` | `Retail = 'retail'`, `Wholesale = 'wholesale'` | `Retail`: `primary`, `Wholesale`: `info` | `ENUM` |
| `DiscountType` | `Fixed = 'fixed'`, `Percentage = 'percentage'` | *(implements `HasLabel` only)* | `ENUM` |
| `ExtraItemActionType` | `Addition = 'addition'`, `Subtraction = 'subtraction'` | `Addition`: `success`, `Subtraction`: `danger` | `ENUM` |
| `SaleInvoiceStatus` | `Draft = 'draft'`, `Finalized = 'finalized'` | `Draft`: `gray`, `Finalized`: `success` | `ENUM` |
| `SaleInvoiceReturnStatus` | `None = 'none'`, `PartiallyReturned = 'partially_returned'`, `FullyReturned = 'fully_returned'` | `None`: `gray`, `PartiallyReturned`: `warning`, `FullyReturned`: `danger` | `ENUM` |
| `SaleChannel` | `Pos = 'pos'`, `BackOffice = 'back_office'` | *(code-only routing enum)* | Not stored |
| `SoundType` | `ScanAdd = 'scan_add'`, `ItemRemoved = 'item_removed'`, `Warning = 'warning'`, `Error = 'error'`, `CheckoutSuccess = 'checkout_success'`, `ActionSuccess = 'action_success'` | *(dispatches `play-sound` event)* | Not stored |

`PriceType` also provides static helpers `toString(self|string|null $value): ?string` and `try(self|string|null $value): ?self`.

### 3.2 Checkout DTO Contracts (`app/DTOs/Checkout/`)

All POS checkout and hold-cart payloads are transformed from validated raw arrays into strict `readonly` DTOs before entering `PosCheckoutService`.

#### `CartItemDTO`

| Canonical Array Key | Property / Type | Validation Constraints in Constructor & `fromArray()` |
| :--- | :--- | :--- |
| `variant_id` | `int $variantId` | Required, numeric, `> 0` |
| `qty` | `float $quantity` | Required, numeric, `> 0` |
| `price_type` | `PriceType $priceType` | Required, valid `PriceType` enum |
| `unit_price` | `float $unitPrice` | Numeric, `>= 0`, defaults to `0.0` in `fromArray()` — **always overwritten server-side by `recalculateTotals()`** |
| `discount_type` | `?DiscountType $discountType` | Optional, valid `DiscountType` enum |
| `discount_amount` | `?float $discountAmount` | Optional, numeric, `>= 0`; if `discount_type === Percentage`, must be `<= 100` |

**Co-dependency rules:**
- If `discount_type === null` and `discount_amount === 0.0`, `discount_amount` normalizes to `null`.
- Specifying `discount_type` without `discount_amount` (or vice versa) throws `InvalidArgumentException`.

#### `CheckoutMetaDataDTO`

| Canonical Array Key | Property / Type | Notes |
| :--- | :--- | :--- |
| `store_id` | `int $storeId` | Required (overwritten server-side with locked `$this->storeId`) |
| `company_id` | `int $companyId` | Required (overwritten server-side with `$this->user->company_id`) |
| `payment_method` | `PaymentMethod $paymentMethod` | Required, valid `PaymentMethod` enum |
| `customer_id` | `?int $customerId` | Optional (`null` = Walk-In Customer) |
| `global_discount_type` | `?DiscountType $globalDiscountType` | Optional |
| `global_discount_amount` | `?float $globalDiscountAmount` | Optional |
| `shipping_destination_id` | `?int $shippingDestinationId` | Optional |
| `shipping_cost` | `?float $shippingCost` | Optional (`?? 0.0` in service) |
| `shipping_address` | `?string $shippingAddress` | Optional (blank → `null`) |
| `extra_items` | `array<ExtraItemDTO> $extraItems` | Defaults to `[]`; accepts `ExtraItemDTO` or array items |
| `draft_invoice_id` | `?int $draftInvoiceId` | Optional; if set, updates existing Draft instead of creating a new one |
| `hold_reference` | `?string $holdReference` | Optional; trimmed, blank → `null` |

#### `ExtraItemDTO`

| Canonical Array Key | Property / Type | Validation Constraints |
| :--- | :--- | :--- |
| `name` | `string $name` | Required, non-blank, trimmed |
| `action_type` | `ExtraItemActionType $actionType` | Required, valid `ExtraItemActionType` enum |
| `amount` | `float $amount` | Required, numeric |
| `notes` | `?string $notes` | Optional (blank → `null`) |

### 3.3 Domain Exceptions (`app/Exceptions/`)

| Exception | Base Class | When Thrown |
| :--- | :--- | :--- |
| `BusinessLogicException` | `\RuntimeException` | Abstract base carrying a localized `getTitle()` + `getMessage()` for user-facing danger toasts |
| `DraftInvoiceUnavailableException` | `BusinessLogicException` | `alreadySettled()` (hints `F4` clear shortcut) when a draft was finalized elsewhere; `notFound()` when missing or deleted |
| `InsufficientStockException` | `\RuntimeException` | Thrown by `InventoryService::recordMovement()` when outbound qty > locked `variant.quantity`; exposes `variant`, `requested`, `available` |
| `CashShiftException` | `BusinessLogicException` | Thrown when `pos_require_open_shift` or `back_office_require_open_shift` blocks finalization (see `cash_shift_rules.md`) |

---

## 4. Pricing, Line-Item Calculations & Validation Rules (L-1 to L-6)

### 4.1 Price Types

| Enum Value | Label | Base Price Column | Min Price Column | Negotiable Column |
| :--- | :--- | :--- | :--- | :--- |
| `retail` | Retail | `retail_price` | `min_retail_price` | `retail_is_price_negotiable` |
| `wholesale` | Wholesale | `wholesale_price` | `min_wholesale_price` | `wholesale_is_price_negotiable` |

- `wholesale` can only be selected when `variant.wholesale_enabled === true`. In Back-Office, the option is disabled via `disableOptionWhen()`; in POS, the Retail/Wholesale toggle is only rendered when `item.wholesale_enabled` is true.
- `unit_price` is strictly **read-only** and always equals `variant.getBasePrice(price_type)`. Users cannot type a custom unit price directly; they must apply a discount.
- Switching `price_type` in POS **immediately resets `discountAmount = 0`** to prevent invalid discount carryover.

### 4.2 Line-Item Calculation Steps

#### Step 1 — Resolve authoritative base price
```text
unit_price = variant.getBasePrice(price_type)
  if price_type == 'retail'    -> variant.retail_price
  if price_type == 'wholesale' -> variant.wholesale_price
```

#### Step 2 — Compute raw line subtotal (before any discount)
```text
subtotal = unit_price * quantity
```

#### Step 3 — Compute monetary unit discount
```text
if discount_type == null OR unit_discount_amount <= 0:
    monetary_unit_discount = 0.00

if discount_type == 'fixed':
    monetary_unit_discount = round(unit_discount_amount, 2)

if discount_type == 'percentage':
    monetary_unit_discount = round(unit_price * (unit_discount_amount / 100), 2)
```

> **UI-Preview vs. Server Rounding Nuance:**
> - **Server (`SaleInvoiceItem::monetaryUnitDiscountAmount`):** Rounds `monetary_unit_discount` to 2 decimal places **per unit first**, then multiplies by `quantity`.
> - **Back-Office Preview (`SaleInvoiceForm::recalculateLine`):** Computes percentage line discount directly as `(unit_price * quantity) * (pct / 100)` before rounding the line total.
> - **POS Preview (Alpine.js):** Computes `(unit_price * (pct / 100)) * quantity` without pre-rounding the per-unit discount.
> - On fractional quantities or repeating cents, previews can differ by a few cents. **Server `SaleInvoiceService::recalculateTotals()` is always authoritative.**

#### Step 4 — Compute capped line total discount
```text
line_total_discount = round(min(monetary_unit_discount * quantity, subtotal), 2)
```
The `min(..., subtotal)` cap prevents negative line totals.

#### Step 5 — Compute post-discount line total
```text
tax_rate   = 0.0
tax_amount = round((subtotal - line_total_discount) * tax_rate / 100, 2)   // always 0.00
line_total = round((subtotal - line_total_discount) + tax_amount, 2)
```

#### Step 6 — Compute minimum allowed line subtotal (hidden from cashier)
```text
min_price = variant.getMinimumAllowedPrice(price_type)
  // returns base_price when !isPriceNegotiable(price_type)
  // otherwise returns min_retail_price or min_wholesale_price

minimum_allowed_line_subtotal = min_price * quantity
```

### 4.3 Line-Item Validation Rules (Hard Errors)

| Rule | Condition | Behaviour / Error |
| :--- | :--- | :--- |
| **L-1** | `!variant.isPriceNegotiable(price_type)` AND `unit_discount_amount > 0` | **Hard error:** `sale_invoice.item_not_negotiable`. UI disables discount controls (`Fixed Price` lock pill in POS; disabled fields + immediate wipe in Back-Office). |
| **L-2** | `discount_type == 'percentage'` AND `unit_discount_amount > 100` | **Hard error:** `sale_invoice.percentage_exceeds_100`. Also rejected by `CartItemDTO`. |
| **L-3** | `discount_type == 'fixed'` AND `round(unit_discount_amount, 2) > round(unit_price, 2)` | **Hard error:** `sale_invoice.discount_exceeds_unit_price`. Prevents negative unit prices. |
| **L-4** | `unit_discount_amount > 0` AND `round(unit_price - monetary_unit_discount, 2) < round(min_price, 2)` | **Hard error:** `sale_invoice.item_below_minimum` (Back-Office/Server) / `pos.discount_exceeds_minimum` (POS modal). |
| **L-5** | `price_type == 'wholesale'` AND `variant.hasWholesaleQtyThreshold()` AND `quantity < variant.wholesale_qty_threshold` | **Hard error:** `sale_invoice.wholesale_min_qty_breached`. **POS displays an inline pulsing danger warning and blocks both `Hold Cart` and `Pay Now` — it intentionally does NOT silently switch back to Retail (see S7).** |
| **L-6** | `quantity <= 0` | **Hard error:** Back-Office enforces `min:0.001` (and strips `<= 0` rows in `afterValidate()`). POS `CartItemDTO` & validator enforce `gt:0`; POS stepper removes item when stepped down to `<= 0`. |

### 4.4 POS Item Discount Modal UX Specifics

- Displays a live breakdown card: base unit price, min allowed unit price, net unit price, line subtotal before discount, total line discount, and net line total.
- **Max percentage rounding (`floorPercentage`):** Uses `Math.floor((Math.max(0, pct) * 100) + 1e-9) / 100` so displaying e.g. `16.66%` instead of `16.67%` prevents a user who types the displayed max from failing `L-4` on rounding up.

---

## 5. Invoice-Level Aggregation, Global Discount & Basket Floor (G-1 to G-3)

### 5.1 Aggregation Formulas

```text
subtotals_before_discount_sum = SUM(item.subtotal)
subtotals_after_discount_sum  = SUM(item.line_total)
total_items_discount_sum      = SUM(item.line_total_discount)
total_tax_amount              = SUM(item.tax_amount)                      // always 0.00
total_minimum_allowed         = SUM(item.minimum_allowed_line_subtotal)
```

### 5.2 Global Discount Computation

The global discount applies to **`subtotals_after_discount_sum`** (after item-level discounts have been subtracted).

```text
if discount_type == null OR discount_amount <= 0:
    global_discount_amount = 0.00

if discount_type == 'fixed':
    global_discount_amount = min(discount_amount, subtotals_after_discount_sum)

if discount_type == 'percentage':
    effective_pct          = min(discount_amount, 100)
    global_discount_amount = subtotals_after_discount_sum * (effective_pct / 100)
```

### 5.3 Global Discount Validation Rules (Hard Errors)

| Rule | Condition | Behaviour |
| :--- | :--- | :--- |
| **G-1** | `discount_type == 'percentage'` AND `discount_amount > 100` | **Hard error:** `sale_invoice.percentage_exceeds_100`. |
| **G-2** | `discount_type == 'fixed'` AND `round(discount_amount, 2) > round(subtotals_after_discount_sum, 2)` | **Hard error:** `sale_invoice.grand_total_discount_exceeds_total`. |
| **G-3** *(Critical)* | `round(subtotals_after_discount_sum - global_discount_amount, 2) < round(total_minimum_allowed, 2)` | **Hard error (basket minimum floor):** `sale_invoice.invoice_discount_breaches_minimum_total` (server) / `sale_invoice.invoice_below_minimum_after_global` (Back-Office) / `pos.discount_exceeds_minimum_total` (POS). |

### 5.4 Max Global Discount Hint

```text
max_fixed_global_discount = max(0, subtotals_after_discount_sum - total_minimum_allowed)
max_pct_global_discount   = subtotals_after_discount_sum > 0
                              ? (max_fixed_global_discount / subtotals_after_discount_sum) * 100
                              : 0
```

- **POS Terminal:** Formats percentage hint using `floorPercentage()` (never rounds above the true ceiling).
- **Back-Office Form:** Formats suffix hint using `round($maxPercentage, 2)`.

### 5.5 Dynamic POS Re-Validation After Cart Edits

Because a cashier can apply a global discount and *then* remove items, decrease quantities, or add line-level discounts:

- `isGlobalDiscountViolated` is a live Alpine getter checking `roundMoney(cartSubtotalAfterItemsDiscount - cartGlobalDiscount) < cartMinAllowedTotal`.
- When `true`, the Global Discount button highlights red, a clickable inline danger banner (`globalDiscountViolationMessage`) shows the new maximum allowable discount, and **`hasInvalidCartItems` becomes `true`** — disabling both **Hold Cart** and **Pay Now** until resolved.
- Removing the **last item** in the POS cart automatically resets `globalDiscountAmount = 0` and `globalDiscountType = 'fixed'`.

---

## 6. Extra Items, Shipping Cost & Grand Total Assembly (E-1, E-2)

### 6.1 Extra Items

Extra items are invoice-level adjustments independent of products, inventory, and minimum-price floors (e.g., service charges, wrapping fees, coupons, negotiated waivers).

- `action_type = 'addition'` → `signed_amount = +amount`
- `action_type = 'subtraction'` → `signed_amount = -amount`
- `extra_items_total = SUM(signed_amount)` (can be positive, zero, or negative)
- Presets are loaded from `InvoiceExtraItemPreset::query()->forSaleInvoice()->active()->filterByStore($storeId)`.
- **Amount validation nuance:**
  - **POS client modal (`addExtraItem()`):** Requires `name` non-empty and `amount > 0`.
  - **POS server validator (`validateCheckoutPayload()`) & Back-Office (`SaleInvoiceForm`):** Allow `min:0` (`amount >= 0`).

### 6.2 Deliberate Extra Item Rules (E-1 & E-2)

- **RULE E-1 (Intentional — No Basket Floor):** A `subtraction` extra item is **deliberately allowed** to push `total_amount` below `total_minimum_allowed`, even down to `0.00`. Do **not** add a minimum-floor error to extra items.
- **RULE E-2 (Zero Floor on Grand Total):**
  - **Server (`SaleInvoiceService::recalculateTotals`) & POS UI (`cartTotal`):** Clamp `total_amount = max(0, raw_total_amount)`.
  - **Back-Office Form (`SaleInvoiceForm::recalculateTotals`):** Shows the raw negative preview value and dispatches a non-blocking warning toast (`sale_invoice.negative_total_warning` / `deductions_exceed_total_message`); server persists `0.00` when saved/recalculated.

### 6.3 Shipping Cost

- `shipping_cost` is always `>= 0`.
- Added directly to `raw_total_amount` — does **not** affect `total_before_tax`, `global_discount_amount`, or `total_minimum_allowed`.
- Selecting a `ShippingDestination` auto-fills `shipping_cost = destination.cost` and `shipping_address = destination.name` (both remain editable afterward).
- **POS vs. Back-Office nuance:**
  - **POS `applyShipping()`:** Rejects `cost > 0` without a `shipping_destination_id` (`pos.shipping_destination_required`).
  - **Back-Office `SaleInvoiceForm`:** Makes `shipping_cost` required when `shipping_destination_id` is selected, but does **not** block entering a manual `shipping_cost` with no destination selected.

### 6.4 Grand Total Assembly Formula (Exact Order)

```text
1. subtotals_before_discount_sum = SUM(unit_price * quantity)
2. subtotals_after_discount_sum  = SUM(line_total)
3. global_discount_amount        = f(discount_type, discount_amount, subtotals_after_discount_sum)
4. total_before_tax              = subtotals_after_discount_sum - global_discount_amount
5. total_tax_amount              = SUM(item.tax_amount)                          // always 0.00
6. extra_items_total             = SUM(signed_amount for all extra_items)        // can be negative
7. shipping_cost                 = invoice.shipping_cost                         // always >= 0
8. raw_total_amount              = total_before_tax + total_tax_amount + shipping_cost + extra_items_total
9. total_amount                  = max(0, raw_total_amount)
   grand_total_discount          = total_items_discount_sum + global_discount_amount
```

### 6.5 Ordered Recalculation Pipeline (11 Steps)

```text
1. For each line item:
   a. Resolve authoritative unit_price from variant (retail_price or wholesale_price)
   b. Compute subtotal = unit_price * quantity
   c. Compute monetary_unit_discount (from discount_type + unit_discount_amount)
   d. Compute line_total_discount = min(monetary_unit_discount * quantity, subtotal)
   e. Compute tax_amount = 0.00 (postponed)
   f. Compute line_total = subtotal - line_total_discount + tax_amount
   g. Compute minimum_allowed_line_subtotal = min_price * quantity
2. Aggregate sums across all line items
3. Compute global_discount_amount from (discount_type, discount_amount, subtotals_after_discount_sum)
4. Compute total_before_tax = subtotals_after_discount_sum - global_discount_amount
5. Compute extra_items_total = SUM(signed_amount)
6. Read shipping_cost (>= 0)
7. Compute raw_total_amount = total_before_tax + total_tax_amount + shipping_cost + extra_items_total
8. Clamp total_amount = max(0, raw_total_amount)
9. Compute grand_total_discount = total_items_discount_sum + global_discount_amount
10. Run validation rules (L-1..L-6, G-1..G-3, E-1..E-2)
11. Persist rounded values (server) / refresh UI displays (client)
```

### 6.6 Precision, Rounding & Hard Error vs. Soft Warning Summary

- All persisted monetary totals (`subtotal`, `line_total_discount`, `line_total`, `tax_amount`, `global_discount_amount`, `grand_total_discount`, `extra_items_total`, `total_before_tax`, `total_tax_amount`, `total_amount`) are rounded with `round(value, 2)`.
- All money comparisons use **`round(a, 2) < round(b, 2)`** (or `roundMoney()` in JS / integer-cents `Math.round(x * 100)` for cash tender) — never raw float comparison.
- **Hard Errors (block submit/hold/checkout):** L-1, L-2, L-3, L-4, L-5, L-6, G-1, G-2, G-3, plus POS insufficient stock (`qty > stock`), POS underpaid cash tender, POS shift-required gate, and empty invoice (`0` items and `0` extras in Back-Office; `0` cart items in POS).
- **Soft Warnings (non-blocking):** `raw_total_amount < 0` due to extra item subtractions (clamped to `0.00` on server & POS; warning toast shown in Back-Office).

---

## 7. Permissions, Roles & Multi-Tenant Scope Boundaries

### 7.1 Role Definitions & User Scope

| Role (`App\Enums\Roles`) | Typical Scope | Notes |
| :--- | :--- | :--- |
| `COMPANY_ADMIN` | Company-level (`store_id = null`) | Granted `ALL_COMPANY_PERMISSIONS` |
| `STORE_MANAGER` | Store-level (`store_id != null`) | Full store operations including POS, shift force-close, returns, shipping destinations |
| `CASHIER` | Store-level (`store_id != null`) | Day-to-day POS & sales; cannot delete drafts, view other shifts, or create shipping destinations |
| `STOCK_CLERK` | Store-level | Read-only on sale invoices; no POS access |
| `ACCOUNTANT` | Company- or Store-level | Read-only on sale invoices, cash shifts, and sale returns; no POS access |

> **Note on `super_admin`:** `User::isSuperAdmin()` currently returns `false` on tenant `User` models; platform super-admins are separate and must not operate the POS terminal.

#### Company-Level vs. Store-Level Behaviour

- **Company-Level (`company_id != null && store_id == null`):** Must select an active store before creating an invoice or using POS. In POS, the selected store persists in session via `User::posActiveStoreSessionKey()`:
  ```text
  pos_active_store_id_{company_id}_{user_id}
  ```
  Switching stores in POS clears the active cart (`clearCart()`). In Back-Office, `store_id` is a `Select` on Create and **disabled + not dehydrated** on Edit (store cannot be changed after draft creation).
- **Store-Level (`company_id != null && store_id != null`):** Permanently locked to `user.store_id`. No store selector is shown in POS or Back-Office.

### 7.2 Role → Permission Matrix (Verified from `config/company_standard_roles.php`)

| Permission String | `company_admin` | `store_manager` | `cashier` | `stock_clerk` | `accountant` |
| :--- | :---: | :---: | :---: | :---: | :---: |
| `view_any_sale_invoice` | Yes | Yes | Yes | Yes | Yes |
| `view_sale_invoice` | Yes | Yes | Yes | Yes | Yes |
| `create_sale_invoice` | Yes | Yes | Yes | No | No |
| `update_sale_invoice` | Yes | Yes | Yes | No | No |
| `delete_sale_invoice` | Yes | Yes | No | No | No |
| `delete_any_sale_invoice` | *(blocked by `canDeleteAny() => false`)* | *(blocked)* | No | No | No |
| `finalize_sale_invoice` | Yes | Yes | Yes | No | No |
| `access_pos` | Yes | Yes | Yes | No | No |
| `create_customer` | Yes | Yes | Yes | No | No |
| `create_shipping_destination` | Yes | Yes | No | No | No |
| `manage_own_cash_shift` | Yes | Yes | Yes | No | No |
| `view_cash_shift` | Yes | Yes | No | No | Yes |
| `create_sale_return` | Yes | Yes | Yes | No | No |

### 7.3 `PosTerminal` Computed Permission Gates (All 9)

| Computed Property | Required Permissions |
| :--- | :--- |
| `canAccess()` *(page gate)* | `access_pos` AND `filled(company_id)` (no `isSuperAdmin()` bypass — see `AR-11`) |
| `canCheckout` | `access_pos` + (`create_sale_invoice` OR `update_sale_invoice`) + `finalize_sale_invoice` |
| `canHoldCart` | `access_pos` + (`create_sale_invoice` OR `update_sale_invoice`) |
| `canDiscardDraft` | `access_pos` + `delete_sale_invoice` |
| `canCreateCustomer` | `access_pos` + `create_customer` |
| `canCreateShippingDestination` | `access_pos` + `create_shipping_destination` |
| `canPrintReceipt` | `view_sale_invoice` |
| `canManageOwnShift` | `access_pos` + `manage_own_cash_shift` |
| `canViewShiftSummary` | `view_cash_shift` |
| `canCreateSaleReturn` | `access_pos` + `create_sale_return` |

**Dynamic draft permission check on server:** `processCheckout()`, `holdCart()`, and `holdAndResumeDraft()` inspect `filled($metaData['draft_invoice_id'] ?? null)`:
- Updating a resumed draft → requires **`update_sale_invoice`** (plus `finalize_sale_invoice` for checkout).
- Creating a new invoice → requires **`create_sale_invoice`** (plus `finalize_sale_invoice` for checkout).

### 7.4 Back-Office `SaleInvoiceResource` Guards

- `canViewAny()` → `view_any_sale_invoice`
- `canView()` → `view_sale_invoice`
- `canCreate()` → `create_sale_invoice`
- `canEdit()` → `update_sale_invoice` AND `!$record->isFinalized()` (and `EditSaleInvoice::mount()` redirects finalized invoices to `view`)
- `canDelete()` → `delete_sale_invoice` AND `!$record->isFinalized()`
- `canDeleteAny()` → **always `false`** (bulk delete disabled for financial records)

---

## 8. POS Terminal Architecture (Livewire, Alpine.js & RPC)

### 8.1 Layout & Page Configuration

- **Class:** `App\Filament\Pages\PosTerminal`
- **Slug / URL:** `pos` (`/app/pos`)
- **Layout:** `filament-panels::components.layout.base` (full-screen, hides panel sidebar/topbar)
- **View:** `resources/views/filament/pages/pos-terminal.blade.php`
- **Assets:** Dedicated Vite entry `resources/css/pos.css` (compiled Tailwind v4 with custom POS palette + self-hosted `@phosphor-icons/web` `regular`/`bold`/`fill` weights; zero external CDN dependencies).
- **Navigation Boundary:** Excluded from Filament panel SPA mode via `CompanyPanelProvider::spaUrlExceptions()` (`PosTerminal::getUrl()`), so navigating into `/app/pos` performs a clean full page load matching its standalone `layout.base` shell.
- **Split Screen:** `40%` Left Cart Panel + `60%` Right Product Catalog Panel, `dir` set dynamically from locale (`rtl` for `ar`, `ltr` for `en`).

### 8.2 State Ownership Boundary

| Owner | State | Notes |
| :--- | :--- | :--- |
| **Livewire (Server)** | `#[Locked]` `storeId`, `storeName`, `currencySymbol`, `storeList`, `categoryList`, `customerList`, `shippingDestinationList`, `paymentMethodList`, `perPage = 10`, `heldCartsCount`, `requireOpenShift`, `backOfficeRequireOpenShift`, `activeShift`, `activeShiftMovements`; plus `search`, `categoryId` | Exposed to Alpine via reactive `$wire` getters — never duplicated into stale local arrays |
| **Alpine.js (`posSystem()`)** | `cart`, `extraItems`, `globalDiscountAmount`, `globalDiscountType`, `shippingCost`, `shippingDestinationId`, `shippingAddress`, `paymentMethod`, `selectedCustomerId`, `selectedCustomerName`, `selectedCategoryId`, `resumedInvoiceId`, `resumedInvoiceNumber`, `resumedHoldReference`, `activeModal`, `modalData`, `checkoutModalData`, `showSuccessModal`, loading guards (`isProcessing`, `isSavingCustomer`, `isSavingDestination`, `isSavingShift`, `isSearchingReturn`, `isLoadingRecentReturns`, `isLoadingHeldInvoices`) | Zero `wire:model` bindings on cart items — eliminates latency & DOM morphing collisions |

### 8.3 Standardized `RpcResponse` & `RpcHandler` Contract

Every RPC method returns the envelope built by `App\Support\RpcResponse`:

```json
{
  "success": true,
  "data": { ... },
  "message": null,
  "errors": {
    "field_name": ["Error message 1"]
  }
}
```

- Factories: `RpcResponse::success(data:)`, `RpcResponse::fromValidator($validator)`, `RpcResponse::error(message:, errors:)`.
- **No duplicate success messages:** When a backend method dispatches a Filament toast notification, it omits `message` from `RpcResponse::success()`.
- **Client routing (`window.RpcHandler.handle(response, targetState, knownFields)`):** Errors matching `knownFields` render only beneath their input fields; unmapped/server errors render in `targetState.error` at the top modal banner.
- **Morph- & SPA-safe registration:** `window.RpcHandler`, `window.createDefaultModalData`, and `window.registerPosSystemComponent` use idempotent `window.*` guards so re-evaluation never throws `Identifier has already been declared` and `posSystem` registers whether Alpine has initialized yet or not.
- **Strict decimal inputs & shared payload builders:** Item Discount, Global Discount, Shipping Cost, and Extra Items use `type="text" inputmode="decimal"` (matching New Destination `default_cost`) with `parseNonNegativeNumber()` enforcing `/^-?(?:\d+(?:\.\d+)?|\.\d+)$/` (rejecting empty, negative, malformed text, and out-of-range values with zero silent empty-to-zero coercion or clamping). `buildFormattedCart()` and `buildCheckoutMetaData()` pass raw `globalDiscountAmount` / `shippingCost` (never `parseFloat(...) || 0`). *(Cash Shift modal inputs intentionally remain `type="number"` for now — validated server-side by Laravel.)*
- **Double-submit guards:** All mutating RPC buttons (`isProcessing`, `isSavingCustomer`, `isSavingDestination`, `isSavingShift`) guard against duplicate clicks with disabled states and spinners.
- **Reactive error clearing:** Uses immutable object destructuring (`const { [field]: _, ...rest } = this.errors; this.errors = rest;`) for Alpine v3 proxy tracking.
- **String sanitization (`sanitizeValidatedInput()`):** Because Livewire action arguments bypass HTTP `TrimStrings`/`ConvertEmptyStringsToNull` middleware, all RPC methods trim strings and convert blank strings to `null` before persistence.
- **DB transaction isolation:** Public component arrays (`$this->customerList[]`, `$this->shippingDestinationList[]`) are mutated only **after** `DB::transaction()` commits.

### 8.4 Complete POS Livewire Actions & RPC Directory

| Method | Auth Gate | Tx Boundary | Return / Output | Side Effects |
| :--- | :--- | :--- | :--- | :--- |
| `changeStore($newStoreId)` | `canAccess()` + `isCompanyLevel()` | Read-only | Full reload redirect | Validates active store in company, persists session key, redirects with `navigate: false` (`BD-4`) |
| `switchLocale($locale)` | `canAccess()` | None | Full reload redirect | Calls `LocaleService::setCurrentLocale()` + `LanguageSwitch` |
| `scanBarcode($barcode)` | `runPosRpc(['access_pos'])` | Read-only | `RpcResponse` (`status`, `barcode`, `product`) | Exact B-Tree lookup via `BarcodeLookupService::lookup()` (`BD-3`); omits toast spam |
| `processCheckout($cartData, $metaData)` | `create`/`update_sale_invoice` + `finalize_sale_invoice` | Delegated (`PosCheckoutService`) | void + `checkout-successful` event | Finalizes invoice, updates `heldCartsCount`, refreshes shift on error |
| `holdCart($cartData, $metaData)` | `create`/`update_sale_invoice` | Delegated (`PosCheckoutService`) | void + `cart-held-successful` event | Saves/updates Draft, updates `heldCartsCount` |
| `holdAndResumeDraft($cartData, $metaData, $resumeDraftId)` | `create`/`update_sale_invoice` | Delegated (`PosCheckoutService`) | `RpcResponse` (`resumed_draft`, `held_invoice_id`) | Holds current cart (Step 1), updates `heldCartsCount`, then fetches target draft (Step 2) (`AR-2`) |
| `createShippingDestination($data)` | `create_shipping_destination` | Self (`DB::transaction`) | `RpcResponse` (`id`, `name`, `cost`) | Inserts active destination, appends to `$shippingDestinationList` |
| `createCustomer($data)` | `create_customer` | Self (`DB::transaction`) | `RpcResponse` (`id`, `name`, `phone`, `email`, `address`) | Inserts active customer, appends to `$customerList` |
| `getExtraItemPresets()` | `canAccess()` + `storeId` | Read-only | raw `array` | Active `SaleInvoice` presets for store |
| `getHeldInvoices(?$search)` | `access_pos` | Read-only | `RpcResponse` (list) | Refreshes `heldCartsCount` when `$search` is blank |
| `fetchDraftInvoice($invoiceId)` | `access_pos` | Read-only | `RpcResponse` (rehydration payload) | Evaluates live stock warnings |
| `discardDraftInvoice($invoiceId)` | `delete_sale_invoice` | Delegated | `RpcResponse` (`invoice_id`) | Deletes Draft + cascades items/extras, refreshes `heldCartsCount` |
| `getLocalizedCartLabels($variantIds)` | `runPosRpc(['access_pos'])` | Read-only | `RpcResponse` (`variants`) | Returns localized `name` and `uom_name` map scoped to active store |
| `openCashShift($data)` | `manage_own_cash_shift` | Delegated (`CashShiftService`) | `RpcResponse` (`shift`, `movements`) | Opens shift, refreshes `activeShift` state |
| `recordCashMovement($data)` | `manage_own_cash_shift` | Delegated (`CashShiftService`) | `RpcResponse` (`movements`) | Inserts manual movement, refreshes movements |
| `closeCashShift($data)` | `manage_own_cash_shift` | Delegated (`CashShiftService`) | `RpcResponse` (`shift_id`, `show_summary`, `summary`) | Blind close; returns breakdown only if `canViewShiftSummary` |
| `lookupReturnableInvoice($invoiceNumber)` | `create_sale_return` | Read-only | `RpcResponse` (`invoice`) | Exact lookup; cross-store fallback for company-level users |
| `getRecentReturnableInvoices()` | `create_sale_return` | Read-only | `RpcResponse` (`invoices`) | Latest 6 finalized returnable invoices in active store |

### 8.5 Catalog Search & Pagination

- `perPage = 10` `ProductVariant` rows scoped to `storeId` (forces `filterByStore(0)` when a company-level admin has not selected a store).
- Optional `categoryId` filter (`filterByCategory()`).
- **Name-only catalog search (`#searchInput`, `F3`):** Alpine `searchQuery` updates `$wire.set('search', ...)` after debounce and queries `ProductVariant::fullNameSearch($term)` (matches variant or parent product EN/AR names). Default browsing hides inactive variants/products; actively searching surfaces inactive rows with an Inactive badge so cashiers see why an item cannot be sold.
- **Exact barcode scanning (`#barcodeInput`, `F2` + global `Enter`-terminated HID wedge):** Handled by the FIFO `scanQueue` → `scanBarcode()` RPC → `BarcodeLookupService::lookup()` (`BD-3`, `BD-5`).
- Sliding 3-page pagination rendered by `resources/views/filament/pages/pos/catalog-pagination.blade.php` with Prev/Next and a floating loading pill.

### 8.6 Complete Inventory of All 15 POS Modals

All `activeModal` dialogs are teleported to `<body>` via `<template x-teleport="body">`:

1. `showSuccessModal` *(standalone)* — Payment successful summary, invoice number, total, "New Sale" button.
2. `itemDiscount` — Per-item percentage/fixed discount with live floor & subtotal breakdown.
3. `globalDiscount` — Invoice-level percentage/fixed discount with basket minimum floor enforcement.
4. `shipping` — Destination select, editable cost & address, inline "Create New Destination" RPC form.
5. `extraItems` — Presets dropdown, add/remove additions & subtractions, notes.
6. `confirmClearCart` — Confirmation before clearing cart (`F4`).
7. `newCustomer` — Inline RPC customer creation (`name`, `phone`, `email`, `address`).
8. `checkout` — Payment method cards, cash tender/change calculator, non-cash confirmation panels, print receipt checkbox.
9. `holdCart` — Optional `hold_reference` input, "Hold Only (`Enter`)" and "Hold & Print Slip".
10. `heldCarts` — Searchable list of store drafts with Resume, Print Slip, and Discard actions.
11. `cartConflict` — Shown when resuming a draft while active cart is non-empty ("Hold Current & Resume" vs. "Discard Current & Resume").
12. `confirmDiscard` — Confirmation before permanently deleting a held draft.
13. `openShift` — Opening float & notes form (`openCashShift()` RPC).
14. `shiftDrawer` — Active shift movements tab & blind-close count tab.
15. `saleReturn` — `F9` quick lookup modal with exact `invoice_number` search & 6 recent returnable invoices.

---

## 9. POS Checkout Settlement & Payment Flow

### 9.1 Pre-Checkout Guards

`openCheckoutModal()` requires: `cart.length > 0`, `!isProcessing`, `!hasInvalidCartItems`, and `!isCheckoutBlockedByShift`. If `pos_require_open_shift = true` and no shift is open, clicking `Pay Now` plays `warning` sound and opens `openShift` (when `canManageOwnShift` is true).

### 9.2 Checkout Modal Controls

- **Payment Method Cards:** `cash`, `card`, `mobile_wallet`, `instapay` (active) + `split` (disabled `"Coming Soon"` card).
- **Cash Settlement Panel (`paymentMethod === 'cash'`):**
  - `amountTendered` defaults to `Math.round(cartTotal * 100) / 100`.
  - **Exact Amount** button resets tender to exact total.
  - Quick denomination buttons: `+5`, `+10`, `+20`, `+50`, `+100`, `+200`.
  - Live `changeDue` (green) and `shortageAmount` (red) badges.
  - **`isCheckoutUnderpaid` hard block:** `Math.round(tendered * 100) < Math.round(cartTotal * 100)` disables `Place Order`.
  - `amountTendered` and `changeDue` are **client-side UX helpers only** — they are not persisted to the database (see S6).
- **Non-Cash Settlement Panels (`card`, `mobile_wallet`, `instapay`):** Display icon, title, helper instructions, and exact payable amount for terminal/SMS/app confirmation.
- **Thermal Print Checkbox:** `printReceipt` defaults to `true` (visible only when `canPrintReceipt` is true).

### 9.3 Server Validation (`PosTerminal::validateCheckoutPayload()`)

Validates the entire payload strictly against the active tenant and store:
- `cart`: required array, `min:1`
- `cart.*.variant_id`: exists in `product_variants` where `company_id = $companyId` AND `store_id = $storeId`
- `cart.*.qty`: required numeric `gt:0`
- `cart.*.price_type`: required `Rule::enum(PriceType::class)`
- `cart.*.discount_amount`: `required_with:cart.*.discount_type`, nullable numeric `min:0`, `max:999999999.99` (`max:100` when `discount_type === 'percentage'`)
- `cart.*.discount_type`: `required_with:cart.*.discount_amount`, nullable `Rule::enum(DiscountType::class)`
- `meta.store_id`: required, `Rule::in([$storeId])`, exists in active `stores` (`is_active = true`) for `$companyId`
- `meta.company_id`: required, `Rule::in([$companyId])`, exists in `companies`
- `meta.customer_id`: nullable, exists in `customers` for `$companyId`
- `meta.payment_method`: required `Rule::enum(PaymentMethod::class)`
- `meta.global_discount_amount` / `global_discount_type`: mutually `required_with`, numeric `min:0`, `max:999999999.99` (`max:100` when `global_discount_type === 'percentage'`) / enum
- `meta.shipping_destination_id`: nullable, exists in `shipping_destinations` for `$companyId` & `$storeId`
- `meta.shipping_cost`: nullable numeric `min:0`, `max:999999999.99`
- `meta.shipping_address`: nullable string `max:65535`
- `meta.draft_invoice_id`: nullable, exists in `sale_invoices` for `$companyId` & `$storeId`
- `meta.hold_reference`: nullable string `max:255`
- `meta.extra_items`: nullable array; each has required `name` (`max:255`), required `amount` (`numeric`, `gt:0`, `max:999999999.99`), required `action_type` (`Rule::enum(ExtraItemActionType::class)`), nullable `notes` (`max:65535`)

### 9.4 Server Execution & Client Completion

1. `PosCheckoutService::checkout()` runs 4 atomic steps inside `DB::transaction(..., 3)`.
2. Livewire dispatches `checkout-successful` with `invoice_id`, `invoice_number`, and `total`.
3. Alpine opens `showSuccessModal`, loads thermal receipt URL into hidden `<iframe id="receiptPrintFrame">` (if `printReceipt && canPrintReceipt`), clears the cart, and plays `checkout_success` sound.

---

## 10. POS Held Carts / Draft Parking Lifecycle

- **Hold Cart (`F8`):** Opens `holdCart` modal with optional `hold_reference` (`max:255`). Supports **Hold Only (`Enter`)** and **Hold & Print Slip** (if `canPrintReceipt`). Calls `PosCheckoutService::holdCart($cartData, $metaData, $userId)`:
  - Validates cart stock availability without acquiring `FOR UPDATE` row locks on `product_variants` (`lockVariants: false`).
  - Saves or updates the Draft (`status = draft`, `created_by = $userId`), deletes & recreates items/extras on update, and runs `SaleInvoiceService::recalculateTotals()`.
  - **Does NOT deduct stock** and **does NOT require an open cash shift** (see S5).
- **Held Carts List (`F6` / `Alt+H`):** Badge shows `heldCartsCount` (total Draft sale invoices in the active store). `getHeldInvoices()` scopes via `->filterByStore($storeId)`, escapes SQL `LIKE` wildcards (`\`, `%`, `_`) via `escapeLikeWildcards()`, and returns up to **50** latest drafts with server-side search across:
  - `hold_reference`
  - `invoice_number`
  - customer `name` / `phone`
  - line item variant or parent product `name_en` / `name_ar`
  Displays 3-item preview (`+N more`), customer (or Walk-In), cashier name, timestamp, and total.
- **Resume & Conflict Resolution (`cartConflict` modal):**
  - If local cart is empty → calls `fetchDraftInvoice()` and immediately hydrates via `applyDraftToCart()`.
  - If local cart is non-empty → opens `cartConflict` modal with two options:
    1. **Hold Current & Resume:** Calls `holdAndResumeDraft()` RPC (saves active cart first, then rehydrates target draft; disabled if active cart has `hasInvalidCartItems`).
    2. **Discard Current & Resume:** Clears local cart and loads target draft.
- **Rehydration (`getDraftInvoiceForRehydration()`):**
  - Refreshes live prices, negotiability flags, minimum prices, wholesale thresholds, and current available stock from the database.
  - Sets `stock_warning = true` if `requestedQty > availableStock`.
  - Falls back any unsupported stored `payment_method` (e.g., legacy `'split'`) to `'cash'`.
- **Resumed Draft Banner:** Shows `resumedInvoiceNumber`, optional `resumedHoldReference`, **Print Slip** button, and **Unlink** (`unlinkResumedCart()` detaches the local cart from the DB draft so subsequent hold/checkout creates a brand-new invoice).
- **Discard Draft:** Opens `confirmDiscard` modal → `discardDraftInvoice()` RPC (requires `delete_sale_invoice`, locks row, deletes draft with FK cascade on items/extras; clears active cart if the discarded draft was currently loaded).
- **Concurrency Safety:** If a draft was finalized or deleted concurrently from another tab or Back-Office, `PosCheckoutService` throws `DraftInvoiceUnavailableException::alreadySettled()` or `notFound()`.

---

## 11. POS Keyboard Shortcuts, Audio Engine, Language Persistence & Thermal Printing

### 11.1 Keyboard Shortcuts (`PosTerminal::SHORTCUTS`)

| Key | Action | Scope / Suppression |
| :--- | :--- | :--- |
| `F2` | Focus dedicated barcode input (`#barcodeInput`) | Suppressed when any modal is open |
| `F3` | Focus product name search input (`#searchInput`) | Suppressed when any modal is open |
| `F4` | Open Confirm Clear Cart modal | Suppressed when any modal is open |
| `F6` / `Alt+H` | Open Held Carts List modal | Suppressed when any modal is open |
| `F8` | Open Hold Cart modal | Requires `canHoldCart`; suppressed when any modal is open |
| `F9` | Open Sale Return lookup modal | Requires `canCreateSaleReturn`; suppressed when any modal is open |
| `Escape` | Close active modal or Success modal | Active only when a modal is open |
| `Enter` | Close Success modal / Submit Checkout / Confirm Hold Only | Active inside `showSuccessModal`, `checkout` (if `!isCheckoutBlocked`), or `holdCart` |

### 11.2 Web Audio Sound Engine

Files: `app/Enums/SoundType.php`, `config/pos_sounds.php`, `resources/views/components/sound-engine.blade.php`.

- Enabled via `POS_SOUNDS_ENABLED` (default `true`), default volume `0.7`, anti-spam `min_interval_ms = 45`.
- Mute preference persisted in `localStorage` key `pos_sound_muted` and synchronized via `pos-sound-state-changed` window event.
- AudioContext unlocks automatically on the first `pointerdown` or `keydown` gesture.
- Supports optional audio file URLs per cue (`config/pos_sounds.php`) with automatic fallback to synthesized Web Audio notes (through a dynamics compressor).
- Listens to Livewire `play-sound` events and direct `window.PosSoundEngine.play(type)` calls.

| `SoundType` Case | Value | Trigger Examples |
| :--- | :--- | :--- |
| `ScanAdd` | `'scan_add'` | Item added/incremented, Back-Office barcode scan hit, return invoice found |
| `ItemRemoved` | `'item_removed'` | Item decremented/removed, cart cleared, draft discarded |
| `Warning` | `'warning'` | Out-of-stock click, max stock reached, discount/shipping rule warning, cart conflict, shift block |
| `Error` | `'error'` | RPC failure, invalid barcode, checkout/hold failure, lookup not found |
| `CheckoutSuccess` | `'checkout_success'` | Successful POS checkout |
| `ActionSuccess` | `'action_success'` | Cart held, draft resumed, customer/destination created, shift opened/moved/closed |

### 11.3 Zero-Loss In-Place Language Switch (`AR ↔ EN`)

1. Cashier clicks the locale button (`EN` / `ع`).
2. Alpine stashes `storeId`, `cart`, `extraItems`, global discount, shipping fields, customer, category, `paymentMethod`, and resumed-draft metadata into `sessionStorage` under `pos_lang_switch_state_{company_id}_{user_id}`.
3. Calls `$wire.switchLocale(targetLocale)` → updates session locale and reloads `/app/pos`.
4. On reload, `restoreLangSwitchState()` reads & deletes the `sessionStorage` entry, verifies `saved.storeId == this.storeId`, restores all cart state, and calls `$wire.getLocalizedCartLabels(variantIds)` to refresh variant `name` and `uom_name` in the new language.

### 11.4 Thermal Receipt Printing

- **Controller:** `App\Http\Controllers\PrintInvoiceController`
- **Route:** `GET /print/invoice/{type}/{id}` (named `invoice.print`)
- **Middleware:** `['auth', ApplyTenantScopes::class]`
- **Authorization:** `Gate::authorize('view_sale_invoice')` for `InvoiceType::SaleInvoice`
- **Views:** `resources/views/print/layouts/thermal-receipt.blade.php` + `resources/views/print/thermal/invoice.blade.php`
- **Behaviour:** Standard `80mm` width, RTL/LTR aware, prints store name + `receipt_header` + `receipt_footer`, shows `hold_reference` when set, renders `*** DRAFT ***` banner on Drafts, auto-triggers `window.print()` on `window.load`.
- **Delivery:** POS prints silently via hidden `<iframe id="receiptPrintFrame">` (appends `?_t=Date.now()` cache-buster on draft slips); Back-Office opens in a new browser tab.

### 11.5 POS Cash Shift & Sale Return Quick-Launch Summary

- **Shift Header Pill:** Displays live Open (green pulse + opened time) or Closed (amber) state; opens `shiftDrawer` or `openShift` when `canManageOwnShift`.
- **Shift-Required Checkout Banner:** Shown above the bottom Pay Bar when `isCheckoutBlockedByShift && storeId`.
- **Sale Return Button (`F9`):** Opens `saleReturn` modal loading 6 recent returnable invoices for the active store plus exact `invoice_number` lookup (company-level users also search across stores). Clicking a result redirects to `SaleReturnInvoiceResource::getUrl('create', ['original_invoice_id' => $id])`. Full rules are documented in [`cash_shift_rules.md`](./cash_shift_rules.md).

---

## 12. Back-Office Sale Invoice Resource (Filament v4 Lifecycle & UI)

### 12.1 Resource Overview (`SaleInvoiceResource`)

- Navigation Group: `Sales`, sort `20`, warning badge showing count of `Draft` sale invoices.
- Pages: `index` (`ListSaleInvoices`), `create` (`CreateSaleInvoice`), `view` (`ViewSaleInvoice`), `edit` (`EditSaleInvoice`).

### 12.2 Form (`SaleInvoiceForm`)

- **Draft Warning Banner:** Displayed on Edit/View when status is `Draft` reminding users that draft totals refresh against live catalog prices.
- **Header Section:**
  - `store_id`: `Select` (active stores, live) for company-level users; `Hidden` for store-level users. Disabled & **not dehydrated** on `edit`.
  - `customer_id`: nullable `Select` (`__('pos.walk_in')` placeholder) with inline `CustomerForm::schema()` create modal.
  - `payment_method`: required `Select` (`PaymentMethod::class`).
  - `notes`: `Textarea` (`rows(1)`).
  - `cash_shift_id`: read-only `TextInput` visible only on finalized `ViewRecord` pages; displays `CashShift::displayLabel()` (or `__('cash_shift.no_linked_shift')` placeholder) with an external link suffix action (`view_cash_shift`) when user has `view_cash_shift`.
- **Main Invoice Items Section:**
  - `barcode_scanner`: auto-focused, `live(onBlur: true)`, clears input after scan, refocuses via `focus-barcode` event, plays `SoundType::ScanAdd` or `Error`.
  - `product_search`: store-scoped `fullNameSearch()` dropdown (limit `30`), renders variant name + barcode badges.
  - `items` Repeater: `addable(false)`, `reorderable(false)`, `cloneable(false)`, blocks duplicate variants with warning toast + sound; holds hidden `product_variant_id` and `purchase_price` snapshot; columns: `price_type` (disables wholesale if `!wholesale_enabled`), `quantity` (UOM suffix, wholesale min hint, `min:0.001`), read-only `unit_price` (min-price helper or non-negotiable label), `subtotal`, `discount_type`, `unit_discount_amount` (dynamic currency/`%` prefix, max allowed discount suffix, rules L-1 to L-4), `line_total_discount`, `line_total`, `notes` (`maxLength(255)`).
  - Section footer displays badges for gross subtotal and sum of line totals.
- **Extra Items Section:** Repeater with `InvoiceExtraItemPreset` picker (`forSaleInvoice()`), `name`, `action_type` (`ExtraItemActionType::class`), `amount` (`minValue(0)`), `notes`.
- **Global Discount Section:** `discount_type`, `discount_amount` (dynamic prefix, max discount suffix, rules G-1 to G-3), `global_discount_amount`.
- **Shipping & Delivery Section:** `shipping_destination_id` (inline `ShippingDestinationResource::getFormSchema()` create modal; auto-fills cost & address), `shipping_cost` (`minValue(0)`, required when destination selected), `shipping_address`.
- **Summary Section:** Disabled/dehydrated display fields for `subtotal`, `extra_items_total`, `grand_total_discount`, `total_amount`.

### 12.3 Pages & Transactional Lifecycle Safety

- **`SavesAndFinalizesDocument` Trait (`HandlesDocumentOperationFailures`):**
  - `validateFormBeforeFinalizeConfirmation()` runs inside `mountUsing()` so invalid/missing required fields appear immediately with a danger toast **before** the finalize confirmation modal opens.
  - `runWithFinalize(Closure $callback)` sets `#[Locked] public bool $shouldFinalize = true` and resets it in `finally`.
  - Create pages clear `$this->record = null` inside `beforeDocumentOperationRollback()` before `$this->halt(true)`. *(Full contract: `document_lifecycle_and_finalization_rules.md` / `AR-14`.)*
- **`CreateSaleInvoice`:**
  - `mutateFormDataBeforeCreate()` sets `created_by` and generates `invoice_number` via `SequenceService::next($companyId, SequenceType::SaleInvoice)`.
  - `afterValidate()` filters out `items` with `quantity <= 0` and halts if both `items` and `extraItems` are empty (extra-items-only invoices are allowed).
  - `afterCreate()` calls `SaleInvoiceService::recalculateTotals()`. If `$shouldFinalize` is true, authorizes `finalize_sale_invoice` and calls `finalize(SaleChannel::BackOffice, Auth::id())`. On **any** exception: `beforeDocumentOperationRollback()` sets `$this->record = null;` and calls `$this->halt(true)` to roll back the transaction and prevent Livewire 404 hydration crashes.
- **`EditSaleInvoice`:**
  - `mount()` redirects finalized invoices straight to `view`.
  - `afterValidate()` matches Create.
  - `afterSave()` calls `recalculateTotals()`, refreshes computed fields into form state, and optionally finalizes under `SaleChannel::BackOffice`. On failure, calls `$this->halt(true)`.
- **`ViewSaleInvoice`:**
  - Eager-loads `cashShift.user` in `resolveRecord()`.
  - Header actions: Draft-only `Finalize` (via `FinalizeDocumentAction`), `Edit`, `Delete`; Always `Print Receipt`; Finalized-only `Create Return`.

### 12.4 Table (`SaleInvoicesTable`)

- Eager-loads `['store', 'customer', 'createdBy', 'finalizedBy', 'cashShift.user']`.
- Default sort: `created_at desc`.
- **Columns:** `invoice_number` (searchable, copyable), `store.name` (company-level only), `customer.name` (`Walk-In` placeholder), `status` (badge), `return_status` (badge, toggleable), `payment_method` (badge, toggleable), `cash_shift_id` (badge, toggleable hidden by default, `displayLabel()`, `__('cash_shift.no_linked_shift')` placeholder, clickable link when `view_cash_shift`), `grand_total_discount` (danger badge, hidden by default), `extra_items_total` (info badge, hidden by default), `total_amount` (success badge, copyable), `createdBy.name`, `created_at`, `finalizedBy.name` (hidden), `finalized_at` (hidden), `updated_at` (hidden).
- **Modal Filters (16 total, 4-column layout):** `store_id`, `invoice_number`, `created_by`, `finalized_by`, `product_barcode`, `product_name`, `has_notes` (ternary), `status`, `return_status`, `payment_method`, `customer_id`, `customer_phone`, `grand_total_discount` range, `total_amount` range, `created_at` range, `finalized_at` range.
- **Record Actions (`ActionGroup`):** `Finalize` (draft only, `FinalizeDocumentAction`), `View`, `Print Receipt`, `Create Return` (finalized only), `Edit` (draft only), `Delete` (draft only).

---

## 13. Side-by-Side Comparison: POS Terminal vs. Back-Office Sale Invoice

| Aspect | POS Terminal (`/app/pos`) | Back-Office (`SaleInvoiceResource`) |
| :--- | :--- | :--- |
| **Sale channel enum** | `SaleChannel::Pos` | `SaleChannel::BackOffice` |
| **Open-shift setting key** | `stores.pos_require_open_shift` | `stores.back_office_require_open_shift` |
| **Empty line items + extra items only** | Blocked (`cart.min:1`) | Allowed (e.g., pure fee invoice) |
| **Stock validation timing** | UI warning + Hold + Checkout (under `lockForUpdate()`) | Only on Finalize (drafts can exceed stock) |
| **Duplicate product scan / click** | Increments qty (new items prepended to top) | Blocks duplicate row with warning toast |
| **Quantity entry** | `+`/`-` integer steppers (preserves fractional qty on resumed drafts) | Free decimal numeric input (`min:0.001`) |
| **Shipping destination rule** | `cost > 0` requires a `shipping_destination_id` | Manual `shipping_cost` allowed without destination |
| **Negative total preview** | Clamped immediately to `0.00` | Shows raw negative preview + warning toast (server clamps to `0.00`) |
| **Extra item `amount` minimum** | Client modal requires `> 0`; server validator allows `>= 0` | Allows `>= 0` (`minValue(0)`) |
| **Max discount `%` hint rounding** | `floorPercentage()` (strict floor) | `round(..., 2)` |
| **`purchase_price` line snapshot** | Currently `null` (see S10) | Populated from variant on item add |
| **Payment settlement UX** | Cash tender/change calculator, denominations, non-cash confirmation panels | Simple `payment_method` dropdown |
| **Held / Draft workflow** | Dedicated `hold_reference`, Hold/Resume/Conflict/Unlink/Discard modals | Standard Draft CRUD table + Edit/View |
| **Receipt printing** | Silent hidden `<iframe>` | Opens in new browser tab |
| **Language switching** | Preserves cart in `sessionStorage` + re-localizes labels | Standard panel reload |

---

## 14. Concurrency, Locking Order, Idempotency & Inventory Ledger

### 14.1 Canonical Lock Order (Deadlock Prevention)

Both `PosCheckoutService::checkout()` and `SaleInvoiceService::finalize()` use `DB::transaction(..., 3)` (3 retry attempts on transient deadlock):

1. **Active `cash_shifts` row** (`lockForUpdate()`) — locked first on both POS checkout and Back-Office finalize to match `closeShift()`.
2. **Draft `sale_invoices` row** (`lockForUpdate()`) — when updating a resumed draft or finalizing an existing invoice.
3. **`sequences` row** (`lockForUpdate()`) — when issuing a new `SI-YYYY-XXXXXX` number.
4. **`product_variants` rows** (`lockForUpdate()`) — during POS draft assembly stock check.
5. **`sale_invoices` + `sale_invoice_items` rows** (`lockForUpdate()`) — inside `SaleInvoiceService::recalculateTotals()`.
6. **`product_variants` row** (`lockForUpdate()`) — inside `InventoryService::recordMovement()` during stock deduction.

### 14.2 Idempotency & Immutability

- **Idempotent finalize:** `SaleInvoiceService::finalize()` re-checks `$invoice->isFinalized()` **inside the row lock and before shift checks** — duplicate clicks or retries exit safely without double-deducting stock.
- **Immutable financial records:** Once `status = finalized`, invoices cannot be edited, deleted, or bulk-deleted in either POS or Back-Office.
- **Inventory deduction contract:** Every line item records one `InventoryMovement` with `type = MovementType::Sale`, `direction = MovementDirection::Out`, `notes = "SI #{$invoice->invoice_number}"`, polymorphic `reference = $invoice`, and enforces `(int) $variant->product->store_id === (int) $invoice->store_id`.
- **Cross-store isolation:** Every POS RPC validates `company_id` and `store_id` explicitly against the authenticated user and locked `$this->storeId`.

---

## 15. Edge-Case & Corner-Case Resolution Matrix

| Scenario | Expected System Behaviour |
| :--- | :--- |
| No items, no extra items | Blocked in both POS and Back-Office. |
| Only extra items, no line items | **Allowed** in Back-Office (e.g., fee invoice); **blocked** in POS (`cart.min:1`). |
| Back-Office repeater row has `quantity <= 0` | Stripped in `afterValidate()` before checking empty invoice. |
| Draft finalized/deleted concurrently in another tab | POS checkout/hold/resume throws `DraftInvoiceUnavailableException` (`alreadySettled` / `notFound`). |
| Two cashiers sell the last unit simultaneously | `InventoryService` locks `product_variants`; second transaction fails with `InsufficientStockException` and rolls back cleanly. |
| Cashier lowers qty below `wholesale_qty_threshold` in POS | Displays pulsing inline danger warning; **does not** switch to Retail; blocks both Hold & Checkout. |
| Cashier switches item `retail` ↔ `wholesale` in POS | Clears `discountAmount = 0` immediately to avoid stale floor breaches. |
| Cashier removes last item from POS cart | Automatically resets `globalDiscountAmount = 0` and `globalDiscountType = 'fixed'`. |
| Cart edit makes existing global discount breach minimum floor | `isGlobalDiscountViolated` turns red, banner shows new max discount, Hold & Pay Now disabled. |
| Extra item subtraction drives total below `total_minimum_allowed` | **Intentionally allowed** (Rule E-1) — no error. |
| Extra item subtraction drives total below `0.00` | Server & POS clamp `total_amount` to `0.00`; Back-Office shows negative preview + warning toast (Rule E-2). |
| Company-level admin switches POS store | Active cart is cleared (`clearCart()`), new store persisted in session. |
| Language switched in POS with active cart | Cart restored only if `saved.storeId == this.storeId`; variant names & UOM labels re-fetched in new locale. |
| Resumed draft uses deprecated/disabled `payment_method` (e.g. `split`) | POS gracefully falls back `paymentMethod` to `'cash'`. |
| User navigates directly to `/edit` URL of a finalized invoice | `EditSaleInvoice::mount()` redirects immediately to `view`. |
| Double-clicking `Finalize` button | Second call hits lock, sees `isFinalized() === true`, exits silently with no duplicate stock deduction. |
| Finalizing fails after `CreateSaleInvoice` inserted draft | `$this->record = null; $this->halt(true);` rolls back DB and prevents Livewire 404 hydration crash. |

---

## 16. Intentional Product Decisions & Known Implementation Nuances

### Intentional Decisions (Not Bugs — Do Not Change Without Approval)

- **S1:** Extra item subtractions intentionally bypass the basket minimum floor (`total_minimum_allowed`, Rule E-1) and floor `total_amount` at `0.00` (Rule E-2).
- **S2:** Tax calculation is intentionally postponed (`tax_rate = 0.0`, `tax_amount = 0.00`).
- **S3:** `Split` payment is intentionally disabled (`Coming Soon` in POS) until the Advanced Payments Plan.
- **S4:** POS requires at least one product line (`cart.min:1`); Back-Office intentionally permits extra-items-only invoices.
- **S5:** POS `Hold Cart` intentionally does **not** require an open cash shift (only finalization/checkout attaches a shift).
- **S6:** POS `amountTendered` and `changeDue` are intentionally client-side UX helpers only (not stored in `sale_invoices`).
- **S7:** Dropping quantity below `wholesale_qty_threshold` in POS intentionally blocks checkout with an inline warning rather than silently switching to Retail.
- **S8:** POS validates stock on UI, Hold, and Checkout; Back-Office intentionally defers stock validation until Finalization so drafts can be prepared ahead of stock arrival.
- **S9:** `SaleInvoiceService::recalculateTotals()` always overwrites `unit_price` from `ProductVariant::getBasePrice()` — client prices are preview-only.
- **S11:** **Draft sequence numbering & accepted gaps in v1.0:** All 4 document types (`SaleInvoice`, `SaleReturnInvoice`, `PurchaseInvoice`, `PurchaseReturn`) consume `SequenceService::next()` on Draft creation and allow hard-deleting Drafts, so discarded drafts can leave sequence gaps in v1.0. Two-stage gap-free official numbering (assigning sequence numbers only on Finalize) is intentionally deferred to Phase 6 (Reports & Tax) in `Out of Scope for v1.md`.

### Known Technical Notes from Live Code (Documented Accurately)

- **S10a (`purchase_price` snapshot):** Back-Office `SaleInvoiceForm::addVariantToInvoice()` snapshots `purchase_price` onto `sale_invoice_items`, whereas `PosCheckoutService::saveDraftInvoice()` does not currently pass `purchase_price` (leaving it `null` on POS-created rows).
- **S10b (Octane static cache TODO):** `SaleInvoiceForm::getCachedVariant()` uses a `static $cache = []` array with an existing `// todo` noting it should be replaced for strict Octane request isolation and eager-loading.
- **S10c (Percentage rounding preview):** Server rounds `monetary_unit_discount` to 2 decimals per unit before multiplying by quantity; Back-Office and POS UI previews compute the line percentage directly before rounding. Server calculation is always authoritative.

---

## 17. Application Layer File Map

| Layer | File Path | Responsibility |
| :--- | :--- | :--- |
| Service | `app/Services/SaleInvoiceService.php` | Authoritative `recalculateTotals()`, `finalize()`, return helpers |
| Service | `app/Services/PosCheckoutService.php` | `checkout()`, `holdCart()`, `getHeldInvoices()`, `getDraftInvoiceForRehydration()`, `discardDraftInvoice()` |
| Service | `app/Services/InventoryService.php` | Atomic ledger mutations & stock locking (`MovementType::Sale`) |
| Service | `app/Services/SequenceService.php` | Race-safe `SI-YYYY-XXXXXX` numbering |
| Model | `app/Models/SaleInvoice.php` | Header model, casts, scopes, relations |
| Model | `app/Models/SaleInvoiceItem.php` | Line model, discount accessors, returnable qty helpers |
| Model | `app/Models/SaleInvoiceExtraItem.php` | Extra item model, `signed_amount` accessor |
| Model | `app/Models/ProductVariant.php` | Pricing, negotiability, wholesale threshold, search scopes |
| Model | `app/Models/ShippingDestination.php` | Store shipping destinations |
| Model | `app/Models/InvoiceExtraItemPreset.php` | Reusable extra item presets (`forSaleInvoice()`) |
| DTO | `app/DTOs/Checkout/CartItemDTO.php` | Strict line-item DTO contract |
| DTO | `app/DTOs/Checkout/CheckoutMetaDataDTO.php` | Strict checkout metadata DTO contract |
| DTO | `app/DTOs/Checkout/ExtraItemDTO.php` | Strict extra item DTO contract |
| Exception | `app/Exceptions/DraftInvoiceUnavailableException.php` | Stale/missing held draft conflicts |
| Exception | `app/Exceptions/InsufficientStockException.php` | Stock deficit exception |
| Support | `app/Support/RpcResponse.php` | Standardized Livewire ↔ Alpine RPC envelope |
| Action | `app/Filament/Actions/FinalizeDocumentAction.php` | Shared Table/View finalize action with `Context::add()` + `report($e)` & `Halt(true)` rollback *(see `document_lifecycle_and_finalization_rules.md`)* |
| Traits | `app/Filament/Concerns/SavesAndFinalizesDocument.php` & `HandlesDocumentOperationFailures.php` | Pre-modal validation, atomic save/finalize, `$shouldFinalize` reset & rollback handling |
| Contract | `app/Contracts/FinalizableDocument.php` & `app/Enums/DocumentOperation.php` | Shared finalizable document contract & `recalculate`/`finalize` enum |
| POS Page | `app/Filament/Pages/PosTerminal.php` + 8 traits under `app/Filament/Concerns/PosTerminal/` | 53-line shell composed of `ComponentSettings`, `Authorization`, `Validation`, `InteractsWithPosExecution`, `ManagesPosStoreAndCatalog`, `HandlesPosCheckoutAndDrafts`, `HandlesPosCashShifts`, `HandlesPosSaleReturns` |
| POS Assets | `resources/css/pos.css` & `vite.config.js` | Dedicated Vite Tailwind v4 bundle + self-hosted `@phosphor-icons/web` (`regular`/`bold`/`fill`); excluded from panel SPA via `CompanyPanelProvider::spaUrlExceptions()` |
| POS View | `resources/views/filament/pages/pos-terminal.blade.php` | POS UI, 15 modals, Alpine `posSystem()` engine, `window.RpcHandler`, `parseNonNegativeNumber()`, `buildCheckoutMetaData()` |
| POS View | `resources/views/filament/pages/pos/catalog-pagination.blade.php` | Sliding 3-page catalog pagination |
| Sound | `config/pos_sounds.php` & `resources/views/components/sound-engine.blade.php` | Web Audio sound engine & mute persistence |
| Print | `app/Http/Controllers/PrintInvoiceController.php` & `resources/views/print/` | Authorized 80mm thermal receipt rendering |
| Resource | `app/Filament/Resources/SaleInvoices/` | Resource, `SaleInvoiceForm`, `SaleInvoicesTable`, 4 CRUD/View pages |
| RBAC | `config/company_permissions.php` & `config/company_standard_roles.php` | Permission registry & default role grants |
| Routes | `routes/web.php` | `invoice.print` route |

---

## 18. Test Suite Coverage Map

| Test File | Scope Covered |
| :--- | :--- |
| `tests/Feature/SaleInvoiceServiceTest.php` | `recalculateTotals()`, `finalize()`, stock deduction, idempotency, store boundaries |
| `tests/Feature/SaleInvoiceDiscountTest.php` | Service-level item/global discounts, non-negotiable rejection, basket minimum floor |
| `tests/Feature/Services/RecalculateSaleInvoiceTotalsWithExtrasTest.php` | Extra items addition/subtraction, Rule E-1 & E-2 clamping |
| `tests/Feature/Filament/SaleInvoiceResourceTest.php` | Back-Office CRUD, Create/Edit/View finalize flows, pre-modal validation, permissions |
| `tests/Feature/Filament/SaleInvoiceDiscountTest.php` | Back-Office reactive form discount calculations & validation rules |
| `tests/Feature/PosTerminalTestCase.php` + 6 split suites (`PosTerminalCatalogAndStoreTest`, `PosTerminalCheckoutTest`, `PosTerminalHeldCartsTest`, `PosTerminalPricingAndDiscountsTest`, `PosTerminalQuickCreateTest`, `PosTerminalValidationTest`) | Checkout, hold/resume/conflict/discard carts, `LIKE` wildcard escaping, `spaUrlExceptions` & Vite/modal guard assertions, store switching, pricing/discounts, quick-create RPCs, validation |
| `tests/Feature/PosTerminalBarcodeScanTest.php`, `PosTerminalCoverageGapsTest.php`, `PosTerminalExceptionHandlingTest.php`, `PosTerminalExceptionRegressionTest.php`, `PosTerminalFractionalQuantityTest.php`, `PosTerminalRunPosActionTest.php`, `PosTerminalRunPosRpcTest.php` | Dedicated `#barcodeInput`/`#searchInput` split, unified runners, exception contracts, fractional UOM qty, coverage gaps |
| `tests/Feature/PosTerminalPermissionsTest.php` | All `PosTerminal` computed gates & server-side `authorizeAction()` rejections |
| `tests/Feature/PosTerminalCashShiftTest.php` | POS shift open/move/close RPCs & `pos_require_open_shift` checkout blocking |
| `tests/Feature/PosTerminalLocaleTest.php` | Locale switching & `getLocalizedCartLabels()` RPC |
| `tests/Feature/PosTerminalReturnTest.php` | POS `F9` returnable invoice lookup & recent invoices RPCs |
| `tests/Feature/PosTerminalSoundTest.php` | Server sound event dispatching |
| `tests/Feature/SaleReturnCashShiftIntegrationTest.php` | Cross-feature integration with sale returns & shifts |
| `tests/Feature/Invoices/PrintInvoiceAuthorizationTest.php` | Thermal receipt route auth, tenant isolation, permission checks |
| `tests/Unit/DTOs/CheckoutDTOTest.php` | `CartItemDTO`, `CheckoutMetaDataDTO`, `ExtraItemDTO` strict validation |
| `tests/Unit/RpcResponseTest.php` | Envelope schema & error normalization |
| `tests/Unit/PaymentMethodTest.php` | Backing values, labels, and colors |
| `tests/Unit/SoundTypeTest.php` | Sound cue backing values & event dispatch |
| `tests/Unit/UserSessionKeyTest.php` | `User::posActiveStoreSessionKey()` scoping |
| `tests/Feature/Filament/FinalizeDocumentActionTest.php`, `SavesAndFinalizesDocumentTest.php` & `tests/Unit/Enums/DocumentOperationTest.php` | Unified document finalization, atomic save/finalize, rollback clearing, `Context::add()` + `report($e)`, and enum backing-value contract |

---

## 19. End-to-End Developer Reproduction Checklist

When rebuilding or porting this feature from scratch using only this document:

1. Create migrations & models for `sale_invoices`, `sale_invoice_items`, `sale_invoice_extra_items`, `shipping_destinations`, `invoice_extra_item_presets`, and `sequences` with every index in Section 2.
2. Implement all backed enums (Section 3.1) with immutable backing values and Filament `HasLabel`/`HasColor` contracts.
3. Implement `SequenceService`, `InventoryService`, `SaleInvoiceService`, and `PosCheckoutService` honoring the canonical lock order (Section 14.1) and exact 11-step calculation pipeline (Section 6.5).
4. Implement the 3 strict Checkout DTOs, domain exceptions, `RpcResponse`, `FinalizableDocument`, `FinalizeDocumentAction`, and `SavesAndFinalizesDocument`.
5. Configure all Spatie permissions and role grants (Section 7.2), including dynamic `create_sale_invoice` vs. `update_sale_invoice` checks on resumed drafts.
6. Build `SaleInvoiceResource` with all form guards, lifecycle hooks (`$this->record = null; $this->halt(true)` on Create failure), pre-modal validation trait, and 16 table filters.
7. Build `PosTerminal` (full-screen Livewire + Alpine.js split layout), keeping the cart 100% client-side, wiring all 17 Livewire actions/RPCs, 15 modals, shortcuts, Web Audio sound engine, `sessionStorage` locale persistence, and silent hidden-iframe 80mm thermal printing.
8. Verify every edge case in Section 15 and cover all layers with the PHPUnit suite mapped in Section 18.

---

## Part II — Historical Decision Log (`AR-1`–`AR-16` POS Decisions)

> **Origin:** Consolidated from the completed POS Core audit (`pos_code_review_audit.md`) and the September 2026 POS Terminal audit (`pos_terminal_comprehensive_audit.md`). Read this section before refactoring `PosTerminal` traits, changing `$slug`/getter overrides, changing `holdAndResumeDraft()` / lock ordering / exception titles, or altering modal validation behavior. Intentional choices documented here are **not bugs** and must not be undone without explicit approval.
>
> **Related Decision Logs:** Back-office exception hierarchy & cross-store `$variant` null guards live in [`document_lifecycle_and_finalization_rules.md`](./document_lifecycle_and_finalization_rules.md) (`FD-1`–`FD-16`, including `AR-3`, `AR-7`, `AR-13`, `AR-14`, `S11`/`FD-14`); Cash Shift decisions live in [`cash_shift_rules.md`](./cash_shift_rules.md) (`AR-8`, `AR-9`, `AR-13` retry); Barcode & UOM decisions live in [`barcode_and_uom_rules.md`](./barcode_and_uom_rules.md) (`BD-1`–`BD-15`).

### 20. Modularized `PosTerminal` Architecture Summary

- **Pure trait-only shell (`app/Filament/Pages/PosTerminal.php`, 53 lines)** composed from **8 cohesive traits** under `App\Filament\Concerns\PosTerminal\` (`+ WithPagination`):
  - `ComponentSettings` (`64 lines`) — Page getters (`getDefaultSlug()`, `getView()`, `getLayout()`, `getNavigation*()`, `getTitle()`, `getHeading()`, `getBreadcrumbs()`) and `SHORTCUTS`.
  - `Authorization` (`114 lines`) — `canAccess()`, 9 `#[Computed]` permission helpers, `authorizeAction()`, `hasAllPermissions()`.
  - `Validation` (`132 lines`) — `sanitizeValidatedInput()`, `validateCheckoutPayload()`.
  - `InteractsWithPosExecution` (`200 lines`) — `dispatchSound()`, `hasActiveStore()`, `runPosAction()`, `runPosRpc()`, `handleBusinessLogicException()`, `logUnexpectedException()`.
  - `ManagesPosStoreAndCatalog` (`414 lines`) — `#[Locked]` store/reference state, locale switch, catalog filtering/pagination, barcode scan, quick-create RPCs, and reference data loaders.
  - `HandlesPosCheckoutAndDrafts` (`500 lines`) — `#[Locked] $heldCartsCount`, `processCheckout()`, `holdCart()`, `holdAndResumeDraft()`, held-cart CRUD/rehydration (with `notifyIfDraftHasMissingItems()` warning toast), extra item presets, and `getLocalizedCartLabels()`.
  - `HandlesPosCashShifts` (`227 lines`) — `#[Locked]` shift state properties, `openCashShift()`, `recordCashMovement()`, `closeCashShift()`, `refreshActiveShiftState()`.
  - `HandlesPosSaleReturns` (`112 lines`) — `lookupReturnableInvoice()`, `getRecentReturnableInvoices()`, `formatReturnableInvoicePayload()`.
- **Deferred v1.1 cleanups** (moved to [`Out of Scope for v1.md`](../Out%20of%20Scope%20for%20v1.md)): `$customerList` on-demand search scaling (`2.3.6`) and non-breaking inline payload deduplication in `HandlesPosCheckoutAndDrafts` (`processCheckout()`, `holdCart()`, `holdAndResumeDraft()` Step 1).

### 21. Historical POS Decision Log (`AR-1`, `AR-2`, `AR-4`, `AR-5`, `AR-6`, `AR-10`, `AR-11`, `AR-12`, `AR-15`, `AR-16`)

| ID | Topic | Chosen Decision | Rejected Alternatives & Why |
| :--- | :--- | :--- | :--- |
| **AR-1** | **Duplicate Variant Lines & Stock Rounding (`1.2`)** | Enforce one line per `variant_id` (`distinct` rule + fail-fast `ValidationException` in `PosCheckoutService::saveDraftInvoice()`), and round once at comparison (`round($quantity, 3) > round((float) $variant->quantity, 3)`). | **Merging/accumulating duplicate lines & creating multiple invoice rows:** One row per `variant_id` is an invariant across POS and Back-Office; merging conflicting `price_type`/`discount` values across duplicate rows is ambiguous, and rounding inside a loop introduces cumulative decimal drift. |
| **AR-2** | **Two-Step `holdAndResumeDraft()` Contract (`1.4`)** | Keep Step 1 (`holdCart`) and Step 2 (`getDraftInvoiceForRehydration`) in separate transactions; always return `held_invoice_id` alongside `resumed_draft: null` on Step 2 failure, dropping redundant `held_invoice_number`/`held_reference`. | **Wrapping both steps in one transaction (rolling back `Cart A`'s hold if `Draft B` fails):** Bad UX — the cashier intended to park `Cart A`; rolling back Step 1 loses the hold and forces an extra manual `F8`. Keeping only `held_invoice_id` cleanly tells Alpine both that Step 1 succeeded (`clearCart` + print slip if toggled) and avoids unused payload fields. |
| **AR-4** | **Unified POS Runners (`InteractsWithPosExecution`) & Coverage-First Refactoring** | Extract `runPosAction()`, `runPosRpc()`, `hasActiveStore()`, `handleBusinessLogicException()`, and `logUnexpectedException()`, keeping `$permissions` and `$requireStore` centralized in both runners, while building `PosTerminalRunPosRpcTest`, `PosTerminalRunPosActionTest`, and `PosTerminalCoverageGapsTest` to lock behavior before reorganization. | **Leaving inline `try/catch`/permission/store boilerplate repeated across 14 POS entrypoints:** Caused drift (9 methods leaked raw `$e->getMessage()`, some skipped `report($e)` or context logging, and unused `failureTitle:` args littered non-notifying RPCs). |
| **AR-5** | **Filament `Page` Settings in Traits (`ComponentSettings`) & `getDefaultSlug()`** | Override Filament `Page` / `HasRoutes` getter methods (`getView()`, `getLayout()`, `getDefaultSlug()`, `getNavigationIcon()`, `getNavigationSort()`, plus label/title getters) inside `ComponentSettings`, and keep `SHORTCUTS` as a trait constant (PHP 8.3). | **Moving `$slug`, `$navigationIcon`, `$navigationSort`, `$view`, `$layout` properties into `ComponentSettings`:** PHP throws a `FatalError` (*"define the same property in the composition... definition differs"*) because `Filament\Pages\Page` / `HasRoutes` already declare those inherited properties with different initial defaults. **Overriding `getSlug()` directly instead of `getDefaultSlug()`:** Would bypass `HasRoutes::getSlug()`'s `PageConfiguration` suffixing. |
| **AR-6** | **Trait-Only `PosTerminal` Modularization (Evolved Option C + Domain Split)** | Split `PosTerminal.php` (~1,911 lines → 53-line shell) purely using PHP traits under `App\Filament\Concerns\PosTerminal\` with `@mixin PosTerminal`: preserving `ComponentSettings`, `Authorization`, and `Validation`, and organizing remaining members into `InteractsWithPosExecution`, `ManagesPosStoreAndCatalog`, `HandlesPosCheckoutAndDrafts`, `HandlesPosCashShifts`, and `HandlesPosSaleReturns`. | **Splitting modals into child Livewire components (Option 3):** Breaks reactive `$wire` coupling between Alpine and server state (`$wire.customerList`, `$wire.activeShift`, shortcuts `F2`–`F9`), adding network round-trips and state sync bugs. **External service/validator classes right now (Option 2):** Deferred to avoid extra indirection and keep pure trait-only cohesion first. **Combining Shifts & Returns in `HandlesPosShiftsAndReturns`:** Replaced with separate traits because Cash Shifts and Sale Returns share different models, services, and permissions. |
| **AR-10** | **`PosCheckoutService` Lock Ordering, Conflict Exceptions, Missing-Item Warning & DTO Image Cleanup (`2.2.1`, `2.2.2`, `2.2.4`, `2.2.5`)** | Order variants with `->orderBy('id')` and lock conditionally (`bool $lockVariants = true`, `false` from `holdCart()`); throw localized `DraftInvoiceUnavailableException` (`notFound` / `alreadySettled`) in `discardDraftInvoice()`; return missing-item warning counts from `getDraftInvoiceForRehydration()` with `Notification::warning()`; remove speculative `method_exists($product, 'getFirstMediaUrl')` check in `PosProductVariantDTO` (`image: null`). | **Locking variants during `holdCart()`:** Holds never decrement inventory, so `FOR UPDATE` locks needlessly block concurrent cashiers finalizing overlapping carts. **Dropping `alreadySettled` vs. `notFound` distinction:** Leaked `ModelNotFoundException` instead of telling cashiers whether a draft was already settled or missing. **Silently skipping null-variant draft lines or auto-deleting FK rows:** Soft-warning preserves existing item data while alerting the cashier. **Keeping dead `getFirstMediaUrl` DTO hook:** `Product` has no media trait today. |
| **AR-11** | **Explicit `int $userId` Symmetry, Active-Store Scope, Validation Bounds & Tenantless Guard (`2.2.3`, `2.3.3`, `2.3.4`, `2.3.7`)** | Require `int $userId` on `PosCheckoutService::holdCart()` and `saveDraftInvoice()` (zero `auth()` in service); enforce `Store::active()` across `stores()`, `changeStore()`, `resolvePersistedStoreId()`, `refreshStoreContext()`, and `Rule::exists('stores')`; add `Rule::forEach` percentage `max:100`, monetary `max:999999999.99`, `extra_items.amount gt:0`, and `meta.draft_invoice_id` store scope; require `company_id` unconditionally in `Authorization::canAccess()` with `?->currency_symbol` fallback. | **Nullable `?int $userId = null` fallback to `auth()->id()`:** Leaves headless callers/tests silently depending on session auth and risks `created_by` mismatch. **Leaving `draft_invoice_id` store isolation only inside `saveDraftInvoice()`:** Validating `store_id` in `Validation` rejects cross-store drafts upfront before starting a transaction. **Allowing `isSuperAdmin()` with `company_id = null` in `canAccess()`:** Every POS RPC and `refreshStoreContext()` requires a tenant `company_id`. |
| **AR-12** | **Single Server-Owned `$wire` Lists & Draft Update Copy (`2.3.1`, `2.3.5`)** | Remove redundant `this.customers.push(created)` / `this.shippingDestinations.push(created)` from Alpine quick-create handlers, relying solely on server-updated `$wire` arrays; distinguish `pos.draft_invoice_updated` from `pos.draft_invoice_created` in `holdCart()` and `holdAndResumeDraft()` Step 1. | **Keeping client `.push(created)` calls alongside `#[Locked]` `$wire` lists:** Alpine `:key="id"` masks duplicate visual rows while mutating `#[Locked]` arrays from JS risks `CannotUpdateLockedPropertyException`. **Reusing `draft_invoice_created` on update:** Confuses cashiers into thinking a duplicate draft was created. |
| **AR-15** | **POS `BusinessLogicException` Toast Title Contract** | Keep `$e->getTitle()` in `InteractsWithPosExecution::runPosAction()` and `HandlesPosCheckoutAndDrafts::holdAndResumeDraft()` Step 1, reserving `$failureTitle` for `ValidationException` and unexpected `Throwable` failures. Update the 2 pre-`BusinessLogicException` global-discount assertions in `PosTerminalTest` to expect `__('sale_invoice.recalculate_failed')`. | **Globally overriding `$e->getTitle()` with `$failureTitle`:** Downgrades specific POS-native headings like `InsufficientStockException` and `DraftInvoiceUnavailableException` into generic *"Checkout Failed"*. **Branching solely for `SaleInvoiceException` in POS:** Adds special-case coupling for minimal wording benefit. |
| **AR-16** | **Sept 2026 POS Audit Closure (`1.2`, `2.1`, `2.3`, `3.3`, `4.3`, `N1`–`N3`)** | (1) Exclude `PosTerminal::getUrl()` via `CompanyPanelProvider::spaUrlExceptions()` **and** convert `RpcHandler`, `createDefaultModalData`, and `posSystem` registration to idempotent `window.*` guards (`1.2`); (2) Document draft sequence gaps in v1.0 as `S11`/`FD-14` and defer two-stage finalize-time numbering to Phase 6 (`2.1`); (3) Switch **Item Discount**, **Global Discount**, **Shipping Cost**, and **Extra Items** to `type="text" inputmode="decimal"`, enforce strict regex `/^-?(?:\d+(?:\.\d+)?|\.\d+)$/` with no empty-to-zero coercion or silent clamping (`100%` / `subtotal`) in `parseNonNegativeNumber()`, extract `buildFormattedCart()`/`buildCheckoutMetaData()` without `parseFloat(...) \|\| 0` (`2.3`); (4) Bundle standalone `resources/css/pos.css` (Tailwind v4 + local `@phosphor-icons/web/{regular,bold,fill}`) via Vite and remove both CDNs, fixing legacy icon classes `ph-bold ph-check` / `ph-fill ph-check-circle` and `bg-linear-to-*` (`3.3`); (5) Add `isSavingDestination` double-submit guard & spinner + remove debug `console.log` (`4.3`); (6) Replace fake `'INV-001'` fallback with `''` (`N1`), standardize `filterByStore()` (`N2`), and escape SQL `LIKE` wildcards (`\`, `%`, `_`) via `escapeLikeWildcards()` (`N3`). **Verified (`2026-12-29`):** `npm run build` (`2.21s`), Pint `pass`, `PosTerminalHeldCartsTest` (`1/6`), `PosTerminalCatalogAndStoreTest` (`1/24`), and live browser verification across production bundle + all 4 modals (`""`, `--5`, `12e`, `-5`, `-10`, `0`, `150%`, `25`) with zero app console errors. | **JS guard only / SPA exception only:** JS guard alone leaks POS CSS into back-office SPA DOM; SPA exception alone leaves `const RpcHandler` violating `rules-3.md`. **Keeping `type="number"` on cart modals:** HTML5 `badInput` silently turned malformed text (`--5`, `12e`, `10..5`) into `""`, which previously coerced to `0`. **Switching Cash Shift modal inputs right now:** Deferred by user choice — they submit to Laravel directly (zero silent-zero risk; browser popup language is minor). **Naive removal of `parseFloat` in live cart state:** Breaks UI math with `NaN`. **Replacing 161 Phosphor icons with Heroicons:** High churn and missing retail icons. **Keeping Play CDN / `unpkg`:** Officially *"not for production"* and fails offline. **Adding DB `UNIQUE(store_id, name)` migration right now:** Extra migration scope not needed to stop double-clicks. |

> **Sept 2026 Audit Closure Record:** All 18 findings in the retired `pos_terminal_comprehensive_audit.md` are now closed (`14` fixed across `AR-1`–`AR-16`/`BD-3`/`BD-5`; `2` outdated: `3.1` product media removed in `AR-10` and `4.5` cashier `view_sale_invoice` gate; `2` deferred/accepted: `2.1` → `S11`/`FD-14` Phase 6 and `3.2` → `2.3.6` v1.1).
