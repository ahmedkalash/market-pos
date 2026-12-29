# Cash Shift & Sale Return Refund Integration — Complete Domain Rules & Architecture Reference

> **Last Updated:** 2026-12-22
>
> **Purpose:** This document is the **single source of truth** for the entire Cash Management feature — consolidating **Phase 1** (POS Cash Shifts, Drawer Movements, Blind Close, Concurrency, and Manager `CashShiftResource`), **Phase 2** (Back-Office Sale Return Refund Integration, Back-Office Sale Invoice Shift Linking, Dual Store Enforcement Settings, Filament Header Switcher, and POS `F9` Sale Return Flow), and all post-review security, concurrency, and UX hardenings.
>
> **Authority:** Every schema column, index, enum value, permission, formula, service method, UI rule, and edge case in this document has been verified against the **live implemented codebase**. Where earlier design plans evolved (for example, replacing the old manual shift-picker design, simplifying `refund_cash_source` on non-shift finalization, and switching breakdown aggregation to fail loudly), this document reflects the **current authoritative implementation**.
>
> **For Future Developers & Fresh AI Sessions:** Read this document before auditing, modifying, or questioning business logic. Section 13 lists intentional product-owner decisions that are **not bugs** and must not be altered without explicit approval.

---

## Table of Contents

1. [Feature Overview, Lifecycle & Scope Boundaries](#1-feature-overview-lifecycle--scope-boundaries)
2. [Core Financial Formulas & Reconciliation Contract](#2-core-financial-formulas--reconciliation-contract)
3. [Database Schema, Migrations & Indexes](#3-database-schema-migrations--indexes)
4. [Backed Enums & Domain Exceptions](#4-backed-enums--domain-exceptions)
5. [Permissions, Roles & Authorization Boundaries](#5-permissions-roles--authorization-boundaries)
6. [Three Decoupled Concerns & Dual Store Enforcement Settings](#6-three-decoupled-concerns--dual-store-enforcement-settings)
7. [Sale Return Cash Source & Finalization Rules](#7-sale-return-cash-source--finalization-rules)
8. [Back-Office Sale Invoices vs. POS Checkout (`SaleChannel`)](#8-back-office-sale-invoices-vs-pos-checkout-salechannel)
9. [Concurrency, Locking, Idempotency & Octane Safety](#9-concurrency-locking-idempotency--octane-safety)
10. [Validation Rules, Sanitization & 3-Tier Error Handling](#10-validation-rules-sanitization--3-tier-error-handling)
11. [Application Layers & UI Touchpoints (Live Implementation Map)](#11-application-layers--ui-touchpoints-live-implementation-map)
12. [Edge-Case & Corner-Case Resolution Matrix](#12-edge-case--corner-case-resolution-matrix)
13. [Intentional Product Decisions (Not Bugs — Do Not Change Without Approval)](#13-intentional-product-decisions-not-bugs--do-not-change-without-approval)
14. [Test Suite Coverage Map & Fresh AI Review Prompt Hook](#14-test-suite-coverage-map--fresh-ai-review-prompt-hook)

---

## 1. Feature Overview, Lifecycle & Scope Boundaries

### 1.1 What Cash Management Does
Cash Management tracks the **physical cash inside a user's drawer** from the moment a shift is opened until the moment it is closed and reconciled, while separately summarizing non-cash payment channels (Card, Mobile Wallet, InstaPay) and official Sale Return refunds for full end-of-shift auditing.

```mermaid
flowchart LR
    A["1. Open Shift (Declare Opening Float)"] --> B["2. Active Shift"]
    B --> C["Finalized Cash Sales (+Drawer)"]
    B --> D["Manual Cash In / Float Top-up (+Drawer)"]
    B --> E["Manual Cash Drop to Safe (-Drawer)"]
    B --> F["Manual Petty Cash Out (-Drawer)"]
    B --> G["Manual Cash Refund (-Drawer)"]
    B --> H["Finalized Cash Sale Returns: Drawer (-Drawer)"]
    B --> I["Non-Cash Sales, Non-Cash Returns & Store-Safe Cash Returns (Audit Only)"]
    C & D & E & F & G & H & I --> J["3. Close Shift (Cashier Blind Count / Manager Force-Close)"]
    J --> K["Lock Expected Cash & Variance (Actual - Expected)"]
```

### 1.2 What It Prevents & Delivers
- Prevents cashier cash skimming, untracked petty cash leakage, shift-handover blame disputes, and mixing opening floats or safe drops with sales revenue.
- Provides full per-shift audit accountability (`user_id`, `closed_by`, `opened_at`, `closed_at`, merged opening/closing `notes`, manual movement reasons, linked finalized sale invoices, and linked finalized sale returns).
- Separates physical drawer cash (`Cash`) from electronic payment channels (`Card`, `MobileWallet`, `Instapay`) so managers can reconcile physical bills, card/Fawry slips, e-wallet SMS notifications, and InstaPay transfers quickly.

### 1.3 Hardware Reality & Multi-PC / Multi-Cashier Model (v1)
- **Cash Drawer Hardware:** Standard retail drawers connect to an **80mm thermal receipt printer** via RJ11 cable and pop open automatically via the printer driver when `window.print()` runs. No hardware SDKs or Laravel drivers are required.
- **1 PC, Morning + Evening Cashiers:** Morning cashier closes Shift #1 and logs out; evening cashier logs in and opens Shift #2.
- **Multiple PCs Simultaneously (1 Cashier per PC):** Multiple cashiers in the same store each log into their own user accounts and run independent concurrent shifts (`company_id` + `store_id` + `user_id`) with zero lock contention.
- **Company-Level Users Across Multiple Stores:** A Company Admin/Owner can simultaneously hold separate open shifts in different stores (e.g., Shift #10 in Store A and Shift #11 in Store B), strictly isolated per store.

### 1.4 Explicitly Deferred to v2 (Out of Current Scope)
- Physical `registers` table for multiple cashiers sharing a single physical drawer concurrently.
- Manager 4-digit PIN override modal directly on the cashier's POS screen.
- Printable 80mm thermal Z-report shift summary slip.
- Cash source (`drawer` vs. `store_safe`) selection on back-office Sale Invoices (all shift-linked cash sales go into the shift drawer, identical to POS).

---

## 2. Core Financial Formulas & Reconciliation Contract

### 2.1 Expected Drawer Cash Formula
```text
expected_cash = round(
    opening_float
    + cash_sales
    + total_cash_in
    - total_cash_out
    - cash_refund_drawer,
    2
)
```

| Component | Included in `expected_cash`? | Sign | Source Query |
| :--- | :---: | :---: | :--- |
| `opening_float` | **Yes** | `+` | `cash_shifts.opening_float` |
| Finalized `Cash` sale invoices (`cash_shift_id = shift.id`) | **Yes** | `+` | `sale_invoices` (`status = finalized`, `payment_method = cash`) |
| Manual `CashIn` movements | **Yes** | `+` | `cash_movements` (`type = cash_in`, `isInflow() === true`) |
| Manual `CashDrop` movements | **Yes** | `-` | `cash_movements` (`type = cash_drop`, `isInflow() === false`) |
| Manual `PettyCashOut` movements | **Yes** | `-` | `cash_movements` (`type = petty_cash_out`, `isInflow() === false`) |
| Manual `CashRefund` movements | **Yes** | `-` | `cash_movements` (`type = cash_refund`, `isInflow() === false`) |
| Finalized `Cash` sale returns with `refund_cash_source = drawer` | **Yes** | `-` | `sale_return_invoices` (`status = finalized`, `refund_method = cash`, `refund_cash_source = drawer`) |
| Non-cash sale invoices (`card`, `mobile_wallet`, `instapay`) | **No** (audit line) | `0` | Summed per channel in `summarizeSales()` |
| Non-cash sale returns (`card`, `mobile_wallet`, `instapay`) | **No** (audit line) | `0` | Summed per channel in `summarizeReturns()` |
| Finalized `Cash` sale returns with `refund_cash_source = store_safe` | **No** (audit line) | `0` | Summed under `cash_refund_store_safe` in `summarizeReturns()` |
| Draft / held carts & invoices/returns with `cash_shift_id = null` | **No** | `0` | Excluded by `filterByCashShift($shift->id)->finalized()` |

### 2.2 Net Cash Movements & Variance Formulas
- **`net_cash_movements`:** `round(total_cash_in - total_cash_out, 2)`
- **`variance`:** `round(actual_cash - expected_cash, 2)`
  - `< 0` → **Short** (`danger` badge, `- <symbol> <amount> — Short`)
  - `> 0` → **Over** (`warning` badge, `+ <symbol> <amount> — Over`)
  - `= 0` → **Balanced** (`success` badge, `<symbol> 0.00 — Balanced`)
  - `null` → Open shift (not yet closed; displays `—` in table and pending verdict in infolist)
- **Negative `expected_cash` Allowed (D7 / Q7):** If cash outflows or drawer refunds exceed cash collected (e.g., opening float `100.00`, drawer refund `250.00` → `expected_cash = -150.00`), the system does **not** block the transaction; closing with `actual_cash = 0.00` accurately records `variance = +150.00`.
- **Precision Rule:** Every monetary aggregation and intermediate sum applies `round((float) ..., 2)` to eliminate floating-point drift.

### 2.3 `CashShiftService::getShiftBreakdown(CashShift $shift)` Return Contract
`getShiftBreakdown()` delegates to 3 focused private aggregation helpers (`summarizeSales()`, `summarizeCashMovements()`, `summarizeReturns()` — 3 indexed `GROUP BY` SQL queries total) and returns these exact 24 keys:

- **Sales:** `opening_float`, `cash_sales`, `card_sales`, `mobile_wallet_sales`, `instapay_sales`, `total_sales`, `invoices_count`
- **Manual Movements:** `cash_in`, `cash_drop`, `petty_cash_out`, `cash_refund`, `total_cash_out`, `net_cash_movements`, `movements_count`
- **Sale Return Refunds:** `cash_refund_drawer`, `cash_refund_store_safe`, `card_refunds`, `mobile_wallet_refunds`, `instapay_refunds`, `total_refunds`, `returns_count`
- **Reconciliation:** `expected_cash`, `actual_cash` (`float|null`), `variance` (`float|null`)

### 2.4 Fail-Loudly Breakdown Aggregation Rule
Because `payment_method`, `cash_movements.type`, `refund_method`, and `refund_cash_source` are stored in `VARCHAR` columns, `summarizeSales()`, `summarizeCashMovements()`, and `summarizeReturns()` read raw column values via `getRawOriginal(...)` and **throw `\RuntimeException` loudly** if they encounter:
- An unrecognized `sale_invoices.payment_method`
- An unrecognized `cash_movements.type`
- An unrecognized or missing `sale_return_invoices.refund_method`
- An unrecognized or missing `sale_return_invoices.refund_cash_source` on a finalized shift-linked `Cash` return

This guarantees `closeShift()` can never silently persist an inaccurate `expected_cash` or mismatched breakdown buckets, and any newly added enum case forgotten in `CashShiftService` fails immediately in development and tests.

---

## 3. Database Schema, Migrations & Indexes

> **Lean Schema Principle:** `cash_shifts` intentionally persists only `opening_float`, `expected_cash`, `actual_cash`, and `variance` (no denormalized per-channel or per-movement columns). Detailed channel/movement/return breakdowns are always computed cleanly on demand from indexed `GROUP BY` queries.

### 3.1 `cash_shifts` Table
Migrations: `2026_12_15_011420_create_cash_shifts_table.php` + `2026_12_22_001221_add_cash_shift_and_sale_return_filter_indexes.php`

| Column | Type | Constraints / Notes |
| :--- | :--- | :--- |
| `id` | `bigint unsigned` | PK |
| `company_id` | `foreignId` | FK → `companies`, `cascadeOnDelete()` |
| `store_id` | `foreignId` | FK → `stores`, `cascadeOnDelete()` |
| `user_id` | `foreignId` | Shift owner/cashier; FK → `users`, `restrictOnDelete()` |
| `closed_by` | `foreignId` (nullable) | User who closed/force-closed; FK → `users`, `nullOnDelete()` |
| `status` | `string(20)` | Default `'open'`; backed by `CashShiftStatus` |
| `open_lock` | `tinyInteger` (nullable) | `1` when `open`, `NULL` when `closed` (partial unique lock) |
| `opening_float` | `decimal(12, 2)` | Default `0` |
| `expected_cash` | `decimal(12, 2)` (nullable) | Snapshot written atomically on close |
| `actual_cash` | `decimal(12, 2)` (nullable) | Counted cash written atomically on close |
| `variance` | `decimal(12, 2)` (nullable) | `actual_cash - expected_cash` written on close |
| `opened_at` | `timestamp` | Shift start timestamp |
| `closed_at` | `timestamp` (nullable) | Shift close timestamp |
| `notes` | `text` (nullable) | Opening notes; closing notes appended with `\n---\n` |
| `created_at` / `updated_at` | `timestamps` | Standard Eloquent timestamps |

**Indexes on `cash_shifts`:**
- `UNIQUE (company_id, store_id, user_id, open_lock)` — `cash_shifts_open_lock_unique`
- `INDEX (company_id, store_id, status)` — `cash_shifts_company_store_status_idx`
- `INDEX (company_id, user_id, opened_at)` — `cash_shifts_company_user_opened_idx`
- `INDEX (company_id, store_id, variance)` — `cash_shifts_company_store_variance_idx`
- `INDEX (company_id, store_id, opened_at)` — `cash_shifts_company_store_opened_idx`

### 3.2 `cash_movements` Table
Migration: `2026_12_15_011421_create_cash_movements_table.php`

| Column | Type | Constraints / Notes |
| :--- | :--- | :--- |
| `id` | `bigint unsigned` | PK |
| `company_id` | `foreignId` | FK → `companies`, `cascadeOnDelete()` |
| `store_id` | `foreignId` | FK → `stores`, `cascadeOnDelete()` |
| `cash_shift_id` | `foreignId` | FK → `cash_shifts`, `cascadeOnDelete()` |
| `user_id` | `foreignId` | User who recorded movement; FK → `users`, `restrictOnDelete()` |
| `type` | `string(30)` | Backed by `CashMovementType` |
| `amount` | `decimal(12, 2)` | Always positive (`>= 0.01`); direction comes from `type` |
| `reason` | `string(255)` | Required trimmed reason |
| `created_at` / `updated_at` | `timestamps` | Standard Eloquent timestamps |

**Indexes on `cash_movements`:**
- `INDEX (cash_shift_id, type)` — `cash_movements_shift_type_idx`
- `INDEX (company_id, store_id, created_at)` — `cash_movements_company_store_created_idx`

*(Note: `cash_movements` strictly stores **manual** drawer actions only. Formal Sale Invoices and Sale Return Invoices are NOT duplicated into `cash_movements`.)*

### 3.3 `sale_invoices` Additions
Migration: `2026_12_15_011421_add_cash_shift_id_to_sale_invoices_table.php`
- `cash_shift_id`: nullable `foreignId` after `store_id`, FK → `cash_shifts`, `nullOnDelete()`.
- `INDEX (cash_shift_id, status, payment_method)` — `sale_invoices_shift_status_payment_idx`.

### 3.4 `sale_return_invoices` Additions
Migrations: `2026_12_19_003856_add_refund_method_and_cash_shift_columns_to_sale_return_invoices_table.php` + `2026_12_22_001221_add_cash_shift_and_sale_return_filter_indexes.php`
- `cash_shift_id`: nullable `foreignId` after `store_id`, FK → `cash_shifts`, `nullOnDelete()`.
- `refund_method`: nullable indexed `string(30)` after `status`, backed by `PaymentMethod`.
- `refund_cash_source`: nullable `string(20)` after `refund_method`, backed by `CashSource`.
- `INDEX (cash_shift_id, status, refund_method, refund_cash_source)` — `sale_return_invoices_shift_refund_idx`.
- `INDEX (company_id, refund_cash_source)` — `sale_return_invoices_company_cash_source_idx`.

### 3.5 `stores` Additions
Migrations: `2026_12_15_011422_add_require_open_shift_to_stores_table.php` + `2026_12_19_003856_rename_require_open_shift_and_add_back_office_require_open_shift_on_stores_table.php`
- `pos_require_open_shift`: `boolean`, default `false` (renamed from `require_open_shift`).
- `back_office_require_open_shift`: `boolean`, default `false` (added right after `pos_require_open_shift`).

---

## 4. Backed Enums & Domain Exceptions

> All persisted enum backing values are **immutable storage keys** locked by explicit assertions in `tests/Unit/CashShiftEnumTest.php`.

### 4.1 `App\Enums\CashShiftStatus` (`HasLabel`, `HasColor`)
| Case | Backing Value | Color |
| :--- | :--- | :--- |
| `Open` | `'open'` | `'success'` |
| `Closed` | `'closed'` | `'gray'` |

### 4.2 `App\Enums\CashMovementType` (`HasLabel`, `HasColor`)
| Case | Backing Value | Color | `direction()` | `isInflow()` |
| :--- | :--- | :--- | :---: | :---: |
| `CashIn` | `'cash_in'` | `'success'` | `+1` | `true` |
| `CashDrop` | `'cash_drop'` | `'warning'` | `-1` | `false` |
| `PettyCashOut` | `'petty_cash_out'` | `'danger'` | `-1` | `false` |
| `CashRefund` | `'cash_refund'` | `'danger'` | `-1` | `false` |

Also exposes `getDescription()` for UI dropdown/modal guidance.

### 4.3 `App\Enums\CashSource` (`HasLabel`, `HasColor`)
| Case | Backing Value | Color | Meaning |
| :--- | :--- | :--- | :--- |
| `Drawer` | `'drawer'` | `'warning'` | Paid from finalizing user's open shift drawer (reduces `expected_cash`) |
| `StoreSafe` | `'store_safe'` | `'info'` | Paid from store safe while shift is open (audit trail only; does not reduce `expected_cash`) |

### 4.4 `App\Enums\SaleChannel`
| Case | Backing Value | Governs |
| :--- | :--- | :--- |
| `Pos` | `'pos'` | `stores.pos_require_open_shift` (used by `PosCheckoutService::checkout()`) |
| `BackOffice` | `'back_office'` | `stores.back_office_require_open_shift` (used by back-office `SaleInvoiceService::finalize()` and all `SaleInvoiceService::finalizeReturn()`) |

### 4.5 Domain Exceptions (All Extend `BusinessLogicException`)
- **`App\Exceptions\CashShiftException`:**
  - `openShiftRequired()` — POS checkout blocked by `pos_require_open_shift`.
  - `backOfficeOpenShiftRequired(?string $title = null)` — Back-office sale or sale return finalize blocked by `back_office_require_open_shift`.
  - `cashSourceRequiredForOpenShift()` — Cash sale return finalized under an open shift while `refund_cash_source === null`.
  - `shiftNotFound(?string $title = null)` — Target shift missing/inaccessible.
  - `alreadyHasOpenShift()` — Duplicate open shift attempt (pre-check or MySQL unique constraint catch).
  - `shiftAlreadyClosed()` — Closing an already-closed shift.
  - `cannotModifyClosedShift()` — Recording a cash movement on a closed/missing shift.
  - `invalidAmount()` — Negative float/actual cash or non-positive movement amount (`<= 0`).
- **`App\Exceptions\SaleReturnException`:**
  - `refundMethodRequired()` — Attempting to finalize a sale return whose `refund_method === null`.
  - `originalInvoiceNotFinalized()` — Attempting to finalize a sale return linked to an unfinalized/draft original `SaleInvoice`.

---

## 5. Permissions, Roles & Authorization Boundaries

### 5.1 Cash Shift Permissions (`config/company_permissions.php`)
1. `view_any_cash_shift` — Access `CashShiftResource` list page.
2. `view_cash_shift` — View shift details, reconciliation summary, expected cash/variance, and receive post-close summary in POS/Header Switcher.
3. `manage_own_cash_shift` — Open own shift, record manual movements on own shift, and close own shift (in POS Terminal and Filament Header Switcher).
4. `force_close_cash_shift` — Manager force-close on any open shift visible in `CashShiftResource`.

### 5.2 Standard Role Matrix (`config/company_standard_roles.php`)

| Role | Cash Shift Permissions | Sale Return Permissions |
| :--- | :--- | :--- |
| **Company Owner / Admin** | All company permissions | All company permissions |
| **Store Manager** | `view_any_cash_shift`, `view_cash_shift`, `manage_own_cash_shift`, `force_close_cash_shift` | `view_any`, `view`, `create`, `update`, `delete`, `delete_any`, `finalize` |
| **Cashier** | `manage_own_cash_shift` *(strictly blind — no `view_cash_shift`)* | `view_any`, `view`, `create`, `update`, `finalize` *(no `delete`)* |
| **Accountant** | `view_any_cash_shift`, `view_cash_shift` *(read-only)* | `view_any`, `view` *(read-only)* |

### 5.3 Hard Security Boundaries
- `CashShiftResource` is strictly **read-only** (`canCreate()`, `canEdit()`, `canDelete()`, `canDeleteAny()` all return `false`).
- `#[Locked]` is enforced on `$shouldFinalize` across **all 8** Create/Edit invoice and return pages (Sales, Sale Returns, Purchases, Purchase Returns), preventing Livewire payload tampering.
- `CreateSaleReturnInvoice::afterCreate()` explicitly verifies `$this->authorize('finalize_sale_return')` before calling `finalizeReturn()`.
- `PosTerminal` keeps shift state properties (`$requireOpenShift`, `$backOfficeRequireOpenShift`, `$activeShift`, `$activeShiftMovements`) `#[Locked]` and enforces `storeId` tenant boundary + `authorizeAction()` on every RPC method.
- `BelongsToCompany` and `BelongsToStore` global scopes isolate all `CashShift` and `CashMovement` queries to the authenticated tenant/store context.

---

## 6. Three Decoupled Concerns & Dual Store Enforcement Settings

### 6.1 The Three Separate Concerns (Why the Old Feature 2 Plan Was Replaced)
The earlier blueprint in `pos_cash_management_guide.md` Section 2 proposed letting users manually pick another cashier's shift from a dropdown and creating a `CashMovement(CashRefund)` row per return. That design was **deliberately replaced** with a cleaner, POS-mirrored decoupled architecture:

| Concern | Column | Owner / Behavior |
| :--- | :--- | :--- |
| **1. Which shift processed the document** | `cash_shift_id` | **Auto-attached on finalize** to the finalizing user's **own** open shift in that store (`null` if none). Users never pick another user's shift. Drafts always keep `cash_shift_id = null`. |
| **2. How the customer was refunded** | `refund_method` (`PaymentMethod`) | Chosen by user (`cash`, `card`, `mobile_wallet`, `instapay`). Auto-populated from original `SaleInvoice->payment_method` (fallback `Cash`), editable before finalize. |
| **3. Where physical cash came from** | `refund_cash_source` (`CashSource`) | Only exists when finalizing a `Cash` return **under an open shift** (`drawer` or `store_safe`, defaults to `drawer`). Hidden when no shift is open, and always `null` on non-cash or non-shift finalization. |

### 6.2 Store Setting 2×2 Matrix
Every sale invoice and sale return belongs to an explicit `store_id` (required on `SaleInvoiceForm`; fixed by the original invoice on `SaleReturnInvoiceForm`). Therefore, enforcement is strictly **per-store** (no company-level override setting):

| `pos_require_open_shift` | `back_office_require_open_shift` | POS Checkout (`SaleChannel::Pos`) | Back-Office Sale & Sale Return Finalize (`SaleChannel::BackOffice`) | Saving Drafts / Held Carts |
| :---: | :---: | :--- | :--- | :--- |
| `false` | `false` | Allowed (`cash_shift_id = null` if closed, attached if open) | Allowed (`cash_shift_id = null` if closed, attached if open) | Always allowed |
| `true` | `false` | **Blocked** without open shift | Allowed without open shift | Always allowed |
| `false` | `true` | Allowed without open shift | **Blocked** without open shift | Always allowed |
| `true` | `true` | **Blocked** without open shift | **Blocked** without open shift | Always allowed |

### 6.3 Company-Level Users (Same Rules, Zero Role Hacks)
Company-level users (Admins/Owners) receive **no exemption** from store shift settings:
- Finalizing a document in Store A evaluates **Store A's** `pos_require_open_shift` / `back_office_require_open_shift` and looks for the Admin's own open shift **in Store A** (never reusing an open shift from Store B).
- Company-level users can open, record movements on, and close per-store shifts directly from either the **Filament Header Shift Switcher** (`HeaderCashShiftSwitcher`) or the **POS Terminal store switcher**.

---

## 7. Sale Return Cash Source & Finalization Rules

### 7.1 `SaleInvoiceService::finalizeReturn()` — Single Source of Truth
Inside `DB::transaction(..., 3)`, after acquiring locks in canonical order (`cash_shifts` → `sale_return_invoices`) and passing the `if ($return->isFinalized()) return;` idempotency guard:

1. **Items/Extras Check:** Must have at least 1 return item or 1 extra item; otherwise throws `\RuntimeException`.
2. **Channel Shift Check (D1):** Calls `$cashShiftService->assertShiftRequirementMet($return->store_id, $activeShift, SaleChannel::BackOffice)` (enforces `back_office_require_open_shift`).
3. **Refund Method Guard:** If `$return->refund_method === null`, throws `SaleReturnException::refundMethodRequired()`.
4. **Cash Source Resolution (`resolveReturnCashSource()` — D2):**
   - If `$return->refund_method !== PaymentMethod::Cash` → returns `null`.
   - Else if `$activeShift === null` (no open shift and store allows it) → returns **`null` automatically**, regardless of whether the Draft previously held `Drawer` or `StoreSafe`.
   - Else (`$activeShift !== null` and `refund_method === Cash`):
     - If `$return->refund_cash_source === null` → throws `CashShiftException::cashSourceRequiredForOpenShift()` (*"Please edit this return and select a cash source (Drawer or Store Safe)."*).
     - Otherwise → returns `$return->refund_cash_source` (`Drawer` or `StoreSafe`).
5. **Original Invoice Finalized Guard:** Locks `SaleInvoice::lockForUpdate()->findOrFail($return->original_invoice_id)` and throws `SaleReturnException::originalInvoiceNotFinalized()` if `! $originalInvoice->isFinalized()`.
6. **Variant Boundary & Stock Restock:** Validates each variant belongs to `$return->store_id`, validates remaining returnable quantity, records `MovementType::SaleReturn` stock-in movements via `InventoryService`, updates return to `Finalized` with `finalized_at`, `finalized_by`, `cash_shift_id = $activeShift?->id`, `refund_cash_source = $resolvedCashSource`, and syncs original invoice `return_status`.

### 7.2 Form & UI Rules (`SaleReturnInvoiceForm`, Create / Edit / View / Table)
- **`original_invoice_id` Pre-fill:** `getCachedOriginalInvoice()` chains `->returnable()` (so `?original_invoice_id=<draft_id>` is ignored) and caches per request via `request()->attributes` (Octane-safe).
- **`invoice_number_input` on Edit:** Disabled on edit (`$operation === 'edit'`), matching `store_id`, so a Draft's original invoice/store cannot diverge after creation.
- **`refund_method` Default:** Auto-populated from original `SaleInvoice->payment_method` (falling back to `PaymentMethod::Cash`), required on Create/Edit, editable before finalize.
- **`refund_cash_source` Visibility & Draft Preservation:**
  - Hidden when `refund_method !== Cash`.
  - On `ViewRecord`: visible whenever `filled($record?->refund_cash_source)` so historical closed-shift records preserve their audit trail.
  - On Create/Edit: visible and required **only** when `refund_method === Cash` and `hasActiveShiftForStore($storeId)` is `true` (defaults to `CashSource::Drawer`).
  - On `EditSaleReturnInvoice::mutateFormDataBeforeSave()` and `refreshCashShiftState()`: clears `refund_cash_source = null` **only** when `refund_method !== Cash`. Editing a note on a Draft without an open shift **does not wipe** a cashier's saved `Drawer`/`StoreSafe` choice; cleanup to `null` happens strictly inside `finalizeReturn()` if finalized without a shift.
  - Switching `refund_method` from `Cash` → non-cash clears `refund_cash_source = null` immediately (`afterStateUpdated`) and on the server.
- **Schema-Free Confirmation Modal + Dynamic Amber Warning Callout:**
  - All finalize confirmation modals (`SaleReturnInvoicesTable`, `ViewSaleReturnInvoice`, `EditSaleReturnInvoice`) have **no form fields or toggles**.
  - `SaleReturnInvoiceForm::finalizeModalDescription()` dynamically appends a separate amber warning box (`HtmlString`: `⚠️ Note: You currently have no open shift. Finalizing now will not link this return to any shift and will clear the saved cash source.`) **only** when all 4 conditions hold:
    1. `refund_method === Cash`
    2. `refund_cash_source` is non-empty (`Drawer` or `StoreSafe`)
    3. User has **no open shift** in that store (`! hasActiveShiftForStore($storeId)`)
    4. Store has `back_office_require_open_shift = false` (if `true`, finalization is blocked instead of cleared).
- **Thermal Receipt (`resources/views/print/thermal/return.blade.php`):** Prints localized `refund_method` strictly when `$type === InvoiceType::SaleReturn->value && $invoice->refund_method` (guarding shared `PurchaseReturn` receipts and legacy `null` rows).

---

## 8. Back-Office Sale Invoices vs. POS Checkout (`SaleChannel`)

### 8.1 POS Terminal Flow (`SaleChannel::Pos`)
- **`PosCheckoutService::holdCart()`:** Saves Draft with `cash_shift_id = null`, never checks shift settings, never deducts stock.
- **`PosCheckoutService::checkout($cartData, $metaData, $userId)`:** Inside `DB::transaction(..., 3)`:
  1. Calls `CashShiftService::make()->resolveActiveShiftForCheckout($meta->storeId, $userId, SaleChannel::Pos)` (locks active shift first, enforces `pos_require_open_shift`).
  2. Saves draft with `$activeShift?->id`.
  3. Recalculates totals via `SaleInvoiceService::recalculateTotals()`.
  4. Finalizes via `SaleInvoiceService::make()->finalize($invoice, SaleChannel::Pos, $userId)` (passing `SaleChannel::Pos` skips duplicate shift locking/setting lookup and preserves the already-attached `cash_shift_id`).

### 8.2 Back-Office Sale Invoice Flow (`SaleChannel::BackOffice`)
- `SaleInvoiceService::finalize(SaleInvoice $invoice, SaleChannel $channel = SaleChannel::BackOffice, ?int $userId = null)`:
  - All 4 back-office entry points (`CreateSaleInvoice`, `EditSaleInvoice`, `ViewSaleInvoice`, `SaleInvoicesTable`) pass `SaleChannel::BackOffice` and `(int) Auth::id()`.
  - Inside `DB::transaction(..., 3)`:
    1. Locks the finalizer's open shift first (canonical lock order).
    2. Locks the `SaleInvoice` and exits idempotently if already `Finalized`.
    3. Enforces `back_office_require_open_shift` via `assertShiftRequirementMet()`.
    4. Locks & deducts variant stock, marks `Finalized`, and persists `cash_shift_id = $activeShift?->id`.

---

## 9. Concurrency, Locking, Idempotency & Octane Safety

### 9.1 Canonical Lock Order (Deadlock Prevention)
Every multi-record transaction across POS checkout, back-office sale finalization, sale return finalization, and shift closing acquires row locks in the exact same order:
```text
1. cash_shifts           (finalizer's open shift via lockForUpdate())
2. sale_return_invoices  (return row via lockForUpdate())
3. sale_invoices         (invoice row via lockForUpdate())
4. product_variants      (variant rows via lockForUpdate() ordered by id)
```
Because lock order is never inverted, deadlock cycles cannot form. Checkout and finalization transactions also pass `attempts: 3` to `DB::transaction(..., 3)` for automatic transient deadlock retry.

### 9.2 Per-Operation Concurrency Guarantees
- **Open Shift (`CashShiftService::openShift()`):** Uses an optimistic unique-constraint guard: checks `exists()` inside `DB::transaction()`, inserts with `open_lock = 1`, and catches `UniqueConstraintViolationException` on `cash_shifts_open_lock_unique` to convert simultaneous double-click/2-tab races cleanly into `CashShiftException::alreadyHasOpenShift()`.
- **`open_lock` Anti-Stuck Invariant (`CashShift::booted()`):** `static::saving(...)` automatically sets `$shift->open_lock = $status === CashShiftStatus::Open ? 1 : null;` on every Eloquent insert/update, so a closed shift can never retain `open_lock = 1` and permanently block future shifts.
- **Record Movement (`CashShiftService::recordMovement()`):** Locks the `CashShift` row (`lockForUpdate()`), rejects closed shifts with `cannotModifyClosedShift()`, and inserts the `CashMovement` atomically.
- **Close Shift (`CashShiftService::closeShift()`):** Locks the `CashShift` row (`lockForUpdate()`), rejects already-closed shifts (`shiftAlreadyClosed()`), computes `getShiftBreakdown()` under the lock, calculates `variance = round($roundedActual - $expectedCash, 2)`, merges closing notes onto opening notes with `\n---\n`, and atomically sets `status = Closed`, `open_lock = null`, `closed_by`, `closed_at`, `expected_cash`, `actual_cash`, `variance`.
- **Short-Circuit Optimization (`assertShiftRequirementMet()`):** Returns immediately when `$activeShift !== null` before querying `Store`, avoiding an unnecessary `SELECT` on every open-shift checkout/finalization.

### 9.3 Laravel Octane Compatibility
- `CashShiftService` is completely stateless (resolved via `app(static::class)`).
- `CashShift::resolvedBreakdown()` caches per model instance using an instance property keyed by `"{$this->id}:{$statusVal}:{$updatedAt}"` (never a static array), cleared via `clearBreakdownCache()` on refresh/close.
- `SaleReturnInvoiceForm::getCachedOriginalInvoice()` stores its cache on `request()->attributes` keyed by `'cached_returnable_invoice_'.(Auth::id() ?? 0).'_'.$invoiceId` (automatically cleared at the end of every HTTP request).

---

## 10. Validation Rules, Sanitization & 3-Tier Error Handling

### 10.1 Validation Bounds
- `opening_float`: `required | numeric | decimal:0,2 | min:0 | max:999999999.99`
- `actual_cash`: `required | numeric | decimal:0,2 | min:0 | max:999999999.99`
- `cash_movements.amount`: `required | numeric | decimal:0,2 | min:0.01 | max:999999999.99`
- `cash_movements.type`: `required | Rule::enum(CashMovementType::class)`
- `cash_movements.reason`: `required | string | max:255` (trimmed)
- `notes` (open/close): `nullable | string | max:1000` (trimmed; blank converted to `null`)
- **POS Client Boundary:** Alpine sends raw string/input values to Livewire (never `parseFloat(val) || 0`) and guards all submit buttons with loading flags (`isSavingShift`). `PosTerminal::sanitizeValidatedInput()` trims strings and converts empty strings to `null`.

### 10.2 Standardized 3-Tier Error Handling & Transaction Rollbacks
- **POS RPC (`PosTerminal`):** Returns `RpcResponse::success(...)` / `RpcResponse::fromValidator(...)` / `RpcResponse::error(...)` (no duplicate success message in RPC payload when Filament toast is sent). `BusinessLogicException` → `Log::warning` + user message; unexpected `Throwable` → `Log::error` + `report($e)` + `__('pos.unexpected_error')`.
- **Table & View Finalize Actions (`App\Filament\Actions\FinalizeDocumentAction` + `HandlesDocumentOperationFailures`):**
  1. `BusinessLogicException` → `Log::warning` with tenant/record context + red Filament toast with `$e->getTitle()` / `$e->getMessage()` + `throw (new Halt)->rollBackDatabaseTransaction(true)`.
  2. Unexpected `Throwable` → `Context::add()` + `report($e)` (single log entry) + generic `__('app.unexpected_error')` toast + `throw (new Halt)->rollBackDatabaseTransaction(true)`.
- **Create & Edit Finalize Pages (`App\Filament\Concerns\SavesAndFinalizesDocument`):**
  - `mountUsing()` runs `validateFormBeforeFinalizeConfirmation()` so invalid/missing required fields fail **before** the confirmation modal opens (showing an error toast and highlighting inputs immediately).
  - `runWithFinalize()` wraps `create()` / `save()` in `try { ... } finally { $this->shouldFinalize = false; }` so `$shouldFinalize` is always reset on validation failure or halt.
  - Create pages clear `$this->record = null` via `beforeDocumentOperationRollback()` before `$this->halt(true)` on rollback to prevent Livewire 404 rehydration errors. *(Full contract: `document_lifecycle_and_finalization_rules.md`.)*

---

## 11. Application Layers & UI Touchpoints (Live Implementation Map)

### 11.1 Models & Query Scopes
- **`App\Models\CashShift`:**
  - Traits: `BelongsToCompany`, `BelongsToStore`, `HasFactory`.
  - Relations: `user()` (`withoutGlobalScopes()`), `closedBy()` (`withoutGlobalScopes()`), `movements()`, `saleInvoices()`, `finalizedSaleInvoices()` *(no hardcoded `ORDER BY` so Filament table sorting works)*, `saleReturns()`, `finalizedSaleReturns()` *(no hardcoded `ORDER BY`)*.
  - Helpers: `isOpen()`, `isClosed()`, `displayLabel()` (`"#{$this->id} · {$ownerName}"`), `resolvedBreakdown()`, `clearBreakdownCache()`.
  - `#[Scope]` methods: `open()`, `closed()`, `forUser(int $userId)`, `shortVariance()`, `overVariance()`, `balanced()`, `withDiscrepancy()`, `varianceState(?string $state)`.
- **`App\Models\CashMovement`:** `BelongsToCompany`, `BelongsToStore`; relations `shift()`, `user()`.
- **`App\Models\Store`:** `requiresPosOpenShift(): bool`, `requiresBackOfficeOpenShift(): bool`.
- **`App\Models\SaleInvoice` / `App\Models\SaleReturnInvoice`:** `cashShift()` relation + `filterByCashShift(int $shiftId)` scope.

### 11.2 POS Terminal (`App\Filament\Pages\PosTerminal` + `pos-terminal.blade.php`)
- **Header Shift Pill:** Clickable green pulsing `"Shift Open · HH:MM AM"` or amber `"Shift Closed"` pill (replaces old static badge). Held carts button lives solely in the shopping cart header (deduplicated from POS topbar).
- **Open Shift Modal:** Opening float + optional notes.
- **Tabbed Shift Drawer Modal:**
  - **Tab 1 — Cash Movements:** Type selector (shows N1 warning helper text when `CashRefund` is selected), amount, required reason, and live history list.
  - **Tab 2 — Close Shift:** Blind `actual_cash` input, notes, gentle reminder if active cart is non-empty. On close, cashiers (`! canViewShiftSummary`) get a blind confirmation only (`summary = null`); managers (`canViewShiftSummary`) immediately see the full breakdown including sales, manual movements, return refunds, expected/actual cash, and variance.
- **`pos_require_open_shift` Checkout Guard:** When enabled and no shift is open, displays an amber banner above **Pay Now** with a 1-click **Open Shift** trigger while still permitting cart building and holding.
- **Multi-Store Sync:** `changeStore()` reloads `pos_require_open_shift`, `back_office_require_open_shift`, `activeShift`, and `activeShiftMovements` for the newly selected store (and persists the selected store in session key `'pos_active_store_id_'.$companyId.'_'.$userId`).
- **POS Sale Return (`F9`) Modal:**
  - `lookupReturnableInvoice(string $invoiceNumber)` (searches active store first; for company-level users falls back across stores; distinguishes Not Found vs. Draft vs. Fully Returned).
  - `getRecentReturnableInvoices()` loads up to 6 recent finalized returnable invoices for quick selection.
  - Displays an amber reminder when `back_office_require_open_shift = true` and no shift is open.
  - Opens `CreateSaleReturnInvoice` with `?original_invoice_id={id}` in a new tab.

### 11.3 Filament Topbar Header Switcher (`App\Livewire\HeaderCashShiftSwitcher`)
- Mounted globally into Filament topbar via `CompanyPanelProvider` (`PanelsRenderHook::TOPBAR_LOGO_AFTER`) for users with `manage_own_cash_shift`.
- Renders a matching rounded pill button (`Shift Closed` amber or pulsing green `Shift Open` dropdown listing all open shifts, opening time/store, opening float, `Record Movement`, `Close Shift`, and `Open Another Shift` for company-level users).
- Uses Filament `HasActions` / `HasSchemas` modals; remembers company-level user's last selected store in the same session key as POS.
- Dispatches Livewire event **`cash-shift-updated`** after open/movement/close. Listeners synced live without page reload:
  1. `HeaderCashShiftSwitcher::refreshShifts()`
  2. `ViewCashShift::refreshCashShiftState()`
  3. `ListCashShifts::refreshCashShifts()`
  4. `CashMovementsRelationManager::refreshMovements()`
  5. `CreateSaleReturnInvoice::refreshCashShiftState()`
  6. `EditSaleReturnInvoice::refreshCashShiftState()`

### 11.4 Back-Office `CashShiftResource`
- **Navigation:** Under `__('pos.register')` group, with live green open-shift count badge.
- **`ListCashShifts` Tabs:** `All`, `Open` (`->open()` + green badge), `Discrepancies` (`->withDiscrepancy()` + red badge), `Balanced` (`->balanced()`).
- **`CashShiftsTable`:**
  - Filters: `store_id` (company-level), `user_id`, `status` (`CashShiftStatus::class`), `variance_state` (`Filter::make` preserving `helperText`, shared `$varianceOptions`, `->varianceState()`), and `opened_at` date range.
  - `variance` column uses semantic badge (`formatVarianceBadge()`), and its footer `Sum::make('sum')` uses `formatNetVarianceTotal()` (signed amount only, without per-shift `"Balanced"` label so offsetting discrepancies never display `"Balanced"`).
  - Reusable `makeForceCloseAction()` (shared by Table and `ViewCashShift`) dispatches `cash-shift-updated` on completion and intentionally displays `expected_cash_preview` (D5).
- **`CashShiftInfolist` (5 Sections in Exact Order):**
  1. Shift Details (owner, store, status, opened/closed timestamps, closed by, notes)
  2. Reconciliation Summary (opening float, expected cash, actual cash, variance + verdict)
  3. Manual Drawer Cash Movements (explicitly clarifies only manual drawer actions appear here; sales and formal returns appear in their dedicated sections)
  4. Sale Invoices — Payment Breakdown (Cash, Card, Mobile Wallet, InstaPay, Total Sales, Invoices Count)
  5. Sale Return Invoices (Cash Drawer, Cash Store Safe, Card, Mobile Wallet, InstaPay, Total Refunds, Returns Count)
- **Relation Managers (Exact Tab Order):**
  1. `CashMovementsRelationManager` (with badge count & `cash-shift-updated` listener)
  2. `SaleInvoicesRelationManager` (clickable links to `ViewSaleInvoice`, sortable columns, payment/return-status filters)
  3. `SaleReturnInvoicesRelationManager` (clickable links to `ViewSaleReturnInvoice`, sortable columns, refund-method/cash-source filters)

### 11.5 Sale Invoices, Sale Returns & Store Settings Touchpoints
- **Store Settings (`StoreSchema`):** Independent toggles for `pos_require_open_shift` and `back_office_require_open_shift` with localized helper texts.
- **View Pages (`SaleInvoiceForm` / `SaleReturnInvoiceForm`):** Read-only `cash_shift_id` field displayed on finalized records showing `$record->cashShift->displayLabel()` with a link suffix action to `ViewCashShift` (if user can `view_cash_shift`) and placeholder `__('cash_shift.no_linked_shift')`.
- **Tables (`SaleInvoicesTable` / `SaleReturnInvoicesTable`):** Toggleable `cash_shift_id` column (hidden by default, clickable badge link to `ViewCashShift`), plus `refund_method` and `refund_cash_source` badge columns & filters on `SaleReturnInvoicesTable`.

---

## 12. Edge-Case & Corner-Case Resolution Matrix

| ID | Edge Case | Live Implemented Behavior |
| :--- | :--- | :--- |
| **N1** | Cashier records both a manual POS `CashRefund` movement and a formal `Drawer` Sale Return | Allowed without hard block; explicit warning helper text (`cash_shift.cash_refund_manual_helper`) displayed under `CashRefund` in both POS and Header Switcher. |
| **N2** | Deadlock between checkout, return finalize, and close-shift | All paths follow the exact canonical lock order (`cash_shifts` → `sale_return_invoices` → `sale_invoices` → `product_variants`) with `DB::transaction(..., 3)`. |
| **N3** | Manager closes shift while a sale or return is finalizing | `lockForUpdate()` on `cash_shifts` serializes them; the finalize either commits before close (counted in `expected_cash`) or runs after close (no open shift). |
| **N4** | Switching `refund_method` from `Cash` to non-cash | Cleared to `null` in `afterStateUpdated`, `mutateFormDataBeforeCreate`/`BeforeSave`, and `finalizeReturn()`. |
| **N5 (Evolved → D2)** | Draft saved with `refund_cash_source = Drawer` (or `StoreSafe`), later finalized with **no open shift** (`back_office_require_open_shift = false`) | `finalizeReturn()` automatically clears `cash_shift_id = null` and `refund_cash_source = null` (no error, no modal toggle). `finalizeModalDescription()` displays an amber warning callout box before confirmation. Editing a Draft note without an open shift preserves the Draft's saved value until finalization. |
| **N6** | Manager finalizes a Cashier's draft | Attaches the **Manager's own** open shift (finalizer owns the drawer payout). |
| **N7** | Shared `SaleInvoiceService::finalize()` between POS and Back Office | Differentiated explicitly via `SaleChannel::Pos` vs. `SaleChannel::BackOffice`. |
| **N8** | Shifts with zero returns | Return-refund keys are additive (`0.0`); `expected_cash` calculation is 100% backward-compatible. |
| **N9** | Error logging across all finalize actions | Standardized logging via `FinalizeDocumentAction` (Table/View) and `SavesAndFinalizesDocument` (Create/Edit) sharing `HandlesDocumentOperationFailures`; zero ghost errors, zero raw SQL leaked to UI. |
| **N10** | Draft created with no shift (`refund_cash_source = null`), later finalized while user **does** have an open shift | Strictly **blocked** by `CashShiftException::cashSourceRequiredForOpenShift()`; user must edit the return and choose `Drawer` or `Store Safe`. |
| **E1** | Return creation via `?original_invoice_id=<draft_id>` or finalizing against Draft original invoice | Blocked in both UI (`getCachedOriginalInvoice()` chains `->returnable()`) and service (`finalizeReturn()` throws `SaleReturnException::originalInvoiceNotFinalized()`). |
| **E2** | Finalizing a Draft return with `refund_method = null` | Blocked inside `finalizeReturn()` with `SaleReturnException::refundMethodRequired()`. |
| **E3** | Double-click / stale-tab finalize on an already-finalized invoice or return | Idempotent no-op inside the locked transaction; no pre-lock DB updates exist in any finalize modal. |
| **E4** | Unrecognized or corrupted enum string in `VARCHAR` breakdown columns | `CashShiftService::getShiftBreakdown()` fails loudly with `\RuntimeException` rather than silently omitting money from buckets. |
| **E5** | Offsetting positive & negative shift variances summing to `0.00` in table footer | `CashShiftsTable::formatNetVarianceTotal()` prints `EGP 0.00` without the per-shift `"Balanced"` label. |

---

## 13. Intentional Product Decisions (Not Bugs — Do Not Change Without Approval)

- **D1 — Two Shift Setting Keys Only (`pos_require_open_shift`, `back_office_require_open_shift`):** POS checkout follows `pos_require_open_shift`. Back-office Sale Invoices **and all Sale Returns** (including those launched from POS `F9`) follow `back_office_require_open_shift`. Avoids a confusing 3rd toggle; the POS `F9` modal shows an amber hint when `back_office_require_open_shift = true` and no shift is open.
- **D2 — Cash Source (`Drawer` / `StoreSafe`) Exists Only When Finalizing Under an Open Shift:** Finalizing without an open shift intentionally clears `refund_cash_source` to `null` (warned via dynamic amber callout on Drafts with a saved source), and all finalize confirmation modals stay schema-free.
- **D3 — Manual `CashMovementType::CashRefund` Coexists With Formal Sale Return Drawer Refunds:** Retained for ad-hoc non-invoice refunds, guided by helper text rather than hard blocking.
- **D4 — Default `Cashier` Role Permissions:** Default `Cashier` includes back-office `sale_return` permissions (`view_any`, `view`, `create`, `update`, `finalize`, excluding `delete`) so cashiers can process POS `F9` returns directly; individual companies can uncheck `finalize_sale_return` on their Cashier role if they prefer manager-only approval.
- **D5 — Blind Self-Close vs. Manager Force-Close Visibility:** Cashiers without `view_cash_shift` are strictly blind before and after closing. Managers using `makeForceCloseAction()` intentionally see `expected_cash_preview` because `force_close_cash_shift` is manager-only and managers already have `view_cash_shift`.
- **D6 — Company-Level Users Follow Store Shift Rules (No Exemption):** One uniform rule per store for all roles; company-level users manage per-store shifts via `HeaderCashShiftSwitcher` or the POS store switcher.
- **D7 — Fail-Loudly Breakdown Aggregation:** Unrecognized or missing enum values in `getShiftBreakdown()` throw `\RuntimeException` rather than silently logging and continuing with inconsistent buckets.

### 13.2 Historical Architectural Decision Log (`AR-8`, `AR-9`, `AR-13`)

> Consolidated from the completed POS Core audit (`pos_code_review_audit.md`). Read before adding `is_finite()` checks, `sharedLock()` read transactions, or changing `closeShift()` retry behavior.

| ID | Topic | Chosen Decision | Rejected Alternatives & Why |
| :--- | :--- | :--- | :--- |
| **AR-8** | **Intentionally Omit `is_finite()` Guards vs. Reason & Active-Store Guards in `CashShiftService` (`2.1.1`–`2.1.3`)** | Intentionally drop `is_finite()` checks in `CashShiftService`, validate empty/whitespace `$reason` via `CashShiftException::invalidReason()`, and load `$store = Store::query()->active()->findOrFail($storeId)` in `openShift()` to pass `'company_id' => $store->company_id` explicitly. | **Adding `! is_finite()` guards across service methods:** Redundant defensive clutter because PHP `float` parameters reject `null` (`TypeError`) and Laravel's `numeric` / `decimal:0,2` rules + `json_decode` reject `INF`/`NAN` at the HTTP/Livewire boundary. **Using `\InvalidArgumentException` for blank `$reason`:** `CashShiftException::invalidReason()` keeps domain error contracts & bilingual EN/AR messaging uniform. **Relying solely on `BelongsToCompany::creating` for `company_id`:** Breaks headless queue/artisan callers (`auth()->hasUser() === false`), whereas reading `$store->company_id` from the required `Store::active()` query costs zero extra queries. |
| **AR-9** | **Skip `REPEATABLE READ` `sharedLock()` on `CashShiftService::getShiftBreakdown()` (`2.1.4`)** | Intentionally skip adding `sharedLock()` or forcing read transactions around `getShiftBreakdown()` (`summarizeSales()`, `summarizeCashMovements()`, `summarizeReturns()`). Keep locking strictly on `closeShift()`'s `$shift->lockForUpdate()`. | **Adding `sharedLock()` / locking all shift breakdown reads:** In `closeShift()`, `$shift->lockForUpdate()` already executes before `getShiftBreakdown()`, and no callers wrap `closeShift()` in a parent transaction today. Any minor read skew during standalone breakdown viewing is temporary (resolved on refresh) and does not cause lost updates or corrupted persisted close totals. Adding `sharedLock()` across summary queries adds lock contention for negligible gain until parent transactions are ever introduced. |
| **AR-13** *(retry)* | **`CashShiftService::closeShift()` Deadlock Retry (`3.5`)** | Retry `CashShiftService::closeShift()` with `DB::transaction(..., 3)`. | **Single-attempt transaction:** Vulnerable to transient InnoDB deadlock failures when concurrent sales/returns finalize during shift close. |

---

## 14. Test Suite Coverage Map & Fresh AI Review Prompt Hook

### 14.1 Authoritative PHPUnit Suites
- `tests/Unit/CashShiftEnumTest.php` — Backing-value contracts, EN/AR labels, colors, and `direction()` / `isInflow()` for `CashShiftStatus`, `CashMovementType`, `CashSource`, `SaleChannel`, plus `Store` helpers.
- `tests/Feature/CashShiftServiceTest.php` — Open/record/close lifecycle, `open_lock` uniqueness & post-close reuse, multi-store isolation, full multi-channel/movement/return reconciliation, fail-loudly breakdown exceptions, and `CashShift` variance query scopes.
- `tests/Feature/SaleReturnCashShiftIntegrationTest.php` — 2×2 store setting matrix, `Drawer`/`StoreSafe`/non-cash/no-shift D2 clearing, N10 strict guard, N6 cross-user drafts, company-level multi-store isolation, negative `expected_cash`, idempotency, draft original invoice & null `refund_method` guards.
- `tests/Feature/Filament/CashShiftResourceTest.php` — List tabs, variance/status/date filters, force-close & `cash-shift-updated` dispatch, infolist breakdown, and all 3 Relation Managers (including column sorting & live refresh).
- `tests/Feature/Filament/SaleReturnInvoiceResourceTest.php` — Form defaults/visibility, `#[Locked]` `$shouldFinalize` & `finalize_sale_return` enforcement, `SavesAndFinalizesDocument`, `finalizeModalDescription()` amber warning branches, `?original_invoice_id=` draft filtering, unified error logging, and walk-in returns.
- `tests/Feature/Filament/PosTerminalCashShiftTest.php` — POS shift RPC lifecycle, validation bounds, blind close vs. manager summary, `pos_require_open_shift` guard, and POS `F9` return lookup/recent invoices.
- `tests/Feature/Filament/SaleInvoiceResourceTest.php` & `tests/Feature/SaleInvoiceServiceTest.php` — Back-office `SaleChannel::BackOffice` shift attachment, `back_office_require_open_shift` enforcement, POS channel isolation, and idempotency.

### 14.2 Fresh AI Review Prompt Hook
Include this line whenever running an independent code review in a fresh AI session:

> Before flagging product ambiguities or questioning business rules, read `.z/doc/cash_shift_rules.md` (and `.z/doc/sale_invoice_pos_rules.md`) so you know our intentional product decisions and can audit whether the code strictly matches them.
