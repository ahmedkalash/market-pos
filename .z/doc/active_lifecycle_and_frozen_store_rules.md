# Active / Inactive Lifecycle & Frozen Store Protection — Architecture, Rules & Decision Log (Phase 2)

> **Status:** **DONE — Implemented & Verified**  
> **Last Updated:** 2027-01-02  
> **Mirrored Copy:** [active_lifecycle_and_frozen_store_rules.md](file:///d:/Herd/markt_pos/.z/doc/active_lifecycle_and_frozen_store_rules.md)
>
> **Purpose:** This document is the **single source of truth** for the **Active / Inactive Lifecycle & Frozen Store Protection Architecture (Phase 2)** across `markt_pos`. It documents the live implemented state of the codebase across all **34 Eloquent models**, services, POS Terminal flows, Filament UI controls, historical audit trails, receipts, and authentication endpoints — along with **why** every architectural choice was made over rejected alternatives and the **consequences** of each decision.
>
> **Automated Test Suite Location:** Unit and feature suites live in `tests/Unit/ActiveLifecycle/` and `tests/Feature/ActiveLifecycle/`.
>
> **Related Documentation:**
> - [safe_deletion_and_deactivation_rules.md](file:///d:/Herd/markt_pos/.z/doc/safe_deletion_and_deactivation_rules.md) — Phase 1 safe deletion, `ON DELETE RESTRICT` FKs, Option A+ shared entity governance, and session revocation.
> - [document_lifecycle_and_finalization_rules.md](file:///d:/Herd/markt_pos/.z/doc/document_lifecycle_and_finalization_rules.md) — Back-office document lifecycle, `FinalizableDocument`, `FinalizeDocumentAction`, and `SavesAndFinalizesDocument`.
> - [cash_shift_rules.md](file:///d:/Herd/markt_pos/.z/doc/cash_shift_rules.md) — Cash shift lifecycle and open-shift operational invariants.
> - [sale_invoice_pos_rules.md](file:///d:/Herd/markt_pos/.z/doc/sale_invoice_pos_rules.md) — Back-office Sale Invoices and POS Terminal checkout/held carts.
> - [sale_return_rules.md](file:///d:/Herd/markt_pos/.z/doc/sale_return_rules.md) — Sale Return refund math, quotas, and lifecycle.
> - [implementation_plan_disable_user_transfer_mvp.md](file:///d:/Herd/markt_pos/.z/implementation_plan_disable_user_transfer_mvp.md) — Next planned MVP task (disable silent user transfers between stores).
> - [phase_3_deletion_and_ui_refactor_plan.md](file:///C:/Users/ASUS/.gemini/antigravity/brain/3831c288-377e-45be-bf76-4d1c867194c7/phase_3_deletion_and_ui_refactor_plan.md) — Deferred Phase 3 refactor (`HasDisplayLabel` & `SafeDeletionService` Strategy split).
> - [rules-4.md](file:///d:/Herd/markt_pos/.agents/rules/rules-4.md) — Coding conventions, global-scope policy, and deferred Super Admin scope.
>
> [!CAUTION]
> **For Future Developers & Fresh AI Sessions:** Read **Part II (`ADR-1`–`ADR-19`)** before changing any lifecycle invariant. In particular, do **not**:
> - Mutate child `is_active` columns when a `Store` or `Product` is deactivated (breaks lossless reactivation).
> - Replace `Context` hidden caching in `ActiveStoreGuard` with Laravel's `once()` or mutable `static` arrays.
> - Add `->withoutGlobalScopes()` to `ActiveStoreGuard`, child guards, or audit-user `BelongsTo` relations (causes cross-company data leaks).
> - Move `isRecordFrozenByClosedStore()` onto `BelongsToStore` (misrepresents `User`'s domain state).
> - Remove backend `store_id` immutability enforcement (`assertStoreWasNotChanged()`).
> - Re-introduce `->using(...)` try/catch wrappers on modal `CreateAction`/`EditAction` pages instead of `HandlesBusinessLogicExceptions`.
> - Re-introduce raw `whereRaw('1 = 0')` instead of fail-closed `filterByStore(?int)` / `whereKey([])`.

---

## Table of Contents

### Part I — Living Architecture & Operational Rules
1. [Complete Model Inventory & Effective Active Inheritance](#1-complete-model-inventory--effective-active-inheritance)
2. [Master Governance Matrices & Product Rules](#2-master-governance-matrices--product-rules)
3. [Effective Active Status (`HasActiveStatus`), Eager Loading & Status Hints](#3-effective-active-status-hasactivestatus-eager-loading--status-hints)
4. [Frozen-Store Write Guard & Concurrency Layer](#4-frozen-store-write-guard--concurrency-layer)
5. [Reusable Filament UI Controls, Exception Handling & Closed-Store UX](#5-reusable-filament-ui-controls-exception-handling--closed-store-ux)
6. [Historical Audit-Trail Isolation & Return-Flow Rules](#6-historical-audit-trail-isolation--return-flow-rules)
7. [POS Terminal, Cross-Store Dropdown Lockdown, Filters & Auth Hardening](#7-pos-terminal-cross-store-dropdown-lockdown-filters--auth-hardening)

### Part II — Architectural Decision Log (`ADR-1` to `ADR-19`)
8. [Historical Decision Log (Context, Options, Decisions, Rejected Alternatives & Consequences)](#8-historical-decision-log-adr-1-to-adr-19)

### Part III — Deferred Work & Coordination Notes
9. [Next Tasks & Out-of-Scope Boundaries](#9-next-tasks--out-of-scope-boundaries)

---

## Part I — Living Architecture & Operational Rules

## 1. Complete Model Inventory & Effective Active Inheritance

| Category | Count | Models | Traits / Contracts |
|---|:---:|---|---|
| **SaaS / Tenant Root with `is_active`** | 2 | `Company` (`SoftDeletes`), `Plan` | `HasActiveStatus` |
| **Company-Wide with `is_active` (1-level)** | 4 | `Store`, `Brand`, `Customer`, `Vendor` | `BelongsToCompany`, `HasActiveStatus`. `Brand`/`Customer`/`Vendor` also implement `CompanyWideSharedEntity` + `ProtectsSharedEntityActiveStatus` (Option A+). |
| **Store-Owned with `is_active` (2-level: `store && record`)** | 5 | `Product`, `ProductCategory`, `ShippingDestination`, `InvoiceExtraItemPreset`, `User` *(1-level when `store_id === null`, 2-level when `store_id !== null`)* | `BelongsToCompany`, `BelongsToStore`, `HasActiveStatus` |
| **Store-Owned with `is_active` (3-level: `store && product && variant`)** | 1 | `ProductVariant` | `BelongsToCompany`, `BelongsToStore`, `HasActiveStatus` |
| **Store-Owned WITHOUT `is_active`** | 10 | `Attribute`, `UnitOfMeasure`, `ProductBarcode`, `SaleInvoice`, `SaleReturnInvoice`, `PurchaseInvoice`, `PurchaseReturn`, `CashShift`, `CashMovement`, `InventoryMovement` | `BelongsToCompany`, `BelongsToStore` (**16 total models** use `BelongsToStore`) |
| **Store-Owned Child Tables WITHOUT `BelongsToStore`** | 9 | `AttributeValue`, `SaleInvoiceItem`, `SaleInvoiceExtraItem`, `PurchaseInvoiceItem`, `PurchaseInvoiceExtraItem`, `SaleReturnInvoiceItem`, `SaleReturnExtraItem`, `PurchaseReturnItem`, `PurchaseReturnExtraItem` | All 9 delegate `saving` to `ActiveStoreGuard::guardChildModel()`; 8 also implement `FinalizableDocumentItem` + `ProtectsFinalizedDocumentItem`. |
| **Company-Owned / Utility (No `store_id`, No `is_active`)** | 3 | `Sequence`, `TaxClass`, `OtpVerification` | `Sequence` & `TaxClass` use `BelongsToCompany`; `OtpVerification` is global email-keyed. |

```mermaid
flowchart TD
    S["Store (is_active)"] --> P["Product (raw is_active untouched)"]
    S --> PC["ProductCategory (raw is_active untouched)"]
    S --> SD["ShippingDestination (raw is_active untouched)"]
    S --> IEP["InvoiceExtraItemPreset (raw is_active untouched)"]
    S --> U["Store-Level User (raw is_active untouched)"]
    P --> PV["ProductVariant (raw is_active untouched)"]

    B["Brand (Company-Wide)"] -.->|1-level| E1["isEffectivelyActive() = record.is_active"]
    C["Customer (Company-Wide)"] -.->|1-level| E1
    V["Vendor (Company-Wide)"] -.->|1-level| E1
    PC & SD & IEP & U & P -.->|2-level| E2["isEffectivelyActive() = store.is_active && record.is_active"]
    PV -.->|3-level| E3["isEffectivelyActive() = store.is_active && product.is_active && variant.is_active"]
```

> [!IMPORTANT]
> **Lossless Reactivation Invariant:** Raw `is_active` columns on child records are **never mutated** when a `Store` or `Product` is deactivated, and `$model->is_active` is **never overridden** with an accessor (Filament toggles bind directly to the persisted column). Reactivating a closed store automatically restores every child record whose own flag was `true`.

---

## 2. Master Governance Matrices & Product Rules

### 2.1 Where `is_active` Is Bypassed vs. Enforced

| Surface | Mode | Rule & Rationale |
|---|:---:|---|
| **Document Audit Users** (`created_by`, `finalized_by` on all 4 document models + tables + `/print/invoice/*`) | **BYPASS `is_active`** *(keep `company` scope)* | Historical documents must always attribute deactivated employees and Company Admins. Uses `->withoutGlobalScope('store')` (never `withoutGlobalScopes()`). |
| **Cash Shift & Cash Movement Users** (`user_id`, `closed_by`) | **BYPASS `is_active`** *(keep `company` scope)* | Historical shift accountability across deactivated staff. |
| **Inventory Movement Ledger** (`user_id`, `variant_id`, `store_id`, `reference`) | **BYPASS `is_active`** *(keep `company` scope)* | Immutable stock audit trail. |
| **Historical Line Items & Receipts** (`PrintInvoiceController`, document `View*` pages) | **BYPASS `is_active`** | Printed/viewed historical invoices must faithfully render archived products, customers, vendors, stores, and users. |
| **Creating Returns on an Active Store** (`SaleReturnInvoiceForm`, `PurchaseReturnForm`) | **BYPASS on item/party; ENFORCE on `Store`** | Deactivating a customer, vendor, or product after a sale never blocks a refund/return on an active branch; inactive-item warnings are shown instead. Inactive-store returns are blocked. |
| **Historical Table `SelectFilter`s** (`store_id`, `customer_id`, `vendor_id`, `category_id`, `brand_id`, `created_by`, `finalized_by`, `user_id`) | **BYPASS `is_active`** | Managers can always filter historical records by deactivated entities. |
| **Edit Forms Retaining an Existing Assigned FK** | **PASS `$includeId`** | Assigned inactive foreign keys remain selectable/visible via `->active($record?->fk)`. |
| **POS Explicit Search & Held-Cart Resume** | **SHOW with Warning** | Explicit searches show inactive variants as *"Inactive"*; held carts display inline Alpine warnings for deactivated customers/destinations (`customer_is_active` / `shipping_destination_is_active`) and block checkout until resolved. |
| **POS Default Catalog, Barcode Scan, Hold Cart, Checkout, Open-Tab Guards** | **ENFORCE `isEffectivelyActive()`** | Cashiers may only sell active variants of active products in an active store with active customer/shipping destination/presets. |
| **Back-Office `SaleInvoiceForm` & `PurchaseInvoiceForm`** | **ENFORCE `isEffectivelyActive()`** | Enforced in `product_search`, `addVariantToInvoice()`, reactive `extraItems` presets, and `finalize()`. |
| **Cash Shifts & Stock Adjustments** | **ENFORCE active `Store`** | `CashShiftService::openShift()` and `InventoryService::recordMovement()` acquire `sharedLock()` and verify `store.is_active`. |
| **Store Managers Badge & `UsersRelationManager::AssociateAction`** | **ENFORCE `active()`** | Only active managers appear on `StoresTable::managers`; only active users may associate to an active store. |
| **Auth, Livewire, Print & `ForgotPassword`** | **ENFORCE** | `User::canAccessPanel()`, `ApplyTenantScopes`, and `ForgotPassword` block inactive users, suspended companies, and closed-store staff. |
| **Low-Stock Alerts (`ProductVariantObserver`)** | **ENFORCE `isEffectivelyActive()`** | Suppresses alerts when variant, product, or store is inactive; notifies active recipients only; resets `low_stock_alert_fired` via `updateQuietly()`. |

### 2.2 Three-Tier Read / Edit / Transact / Delete Policy

| Tier | Applies To | View / Filter | Edit Details / Toggle `is_active` | Manual Stock Adjust | New Ops / POS / Invoices / Returns | Hard Delete |
|---|---|:---:|:---:|:---:|:---:|:---:|
| **Tier 1: Individually Deactivated** *(active store or company-wide)* | `Store`, `User`, `Product`, `ProductVariant`, `ProductCategory`, `Brand`, `Customer`, `Vendor`, `ShippingDestination`, `InvoiceExtraItemPreset` | YES | YES *(Option A+ for `Brand`/`Customer`/`Vendor`)* | YES *(if store active)* | **NO** for new ops; **YES** for historical returns (active store) | Only if unused (`SafeDeletionService`) |
| **Tier 2: Frozen Store** *(`store.is_active = false`)* | All store-owned operational, catalog & document records | Company-Level: **YES** / Store-Level: **NO** | **NO** *(except 4-item whitelist below)* | **NO** | **NO** | Only unused / draft records via `SafeDeletionService::delete()` |
| **Tier 3: Finalized Docs & Immutable Ledgers** | Finalized invoices/returns, `CashShift`, `CashMovement`, `InventoryMovement` | **YES forever** | **NO forever** | N/A | N/A | **NO forever** *(Phase 1 contracts)* |

> **Explicit Tier 2 Whitelist (Permitted While `store.is_active = false`):**
> 1. **Editing or reactivating the `Store` itself** (`Store` does not use `BelongsToStore`).
> 2. **Auto-seeding default catalog settings** inside `SeedDefaultStoreCatalogSettingsAction` wrapped in `BelongsToStore::withoutActiveStoreGuard(...)` when creating a new inactive `Store`.
> 3. **`User` `remember_token`-only updates** (so `ApplyTenantScopes` → `auth()->logout()` → `SessionGuard::cycleRememberToken()` never crashes) and **administrative edits / deactivation / reactivation of existing `User`s** assigned to a closed store. *(Creating a new `User` on an inactive store and assigning `null -> inactive store` remain blocked.)*
> 4. **Hard-deleting unused / draft records** via `SafeDeletionService::delete()` so an empty closed store can be cleaned up and deleted (`delete()` does not fire `saving`/`updating`).
>
> *Session & Remember-Me revocation:* `SafeDeletionService::revokeSessionsForUser()` and `revokeSessionsForStore()` delete active rows from `sessions` and clear `users.remember_token = null` so Remember-Me cookies cannot re-authenticate deactivated users or closed-store staff.

### 2.3 Confirmed Product Rules
- **Pre-Existing Drafts & Held POS Carts:** Finalizing back-office drafts (`SaleInvoiceService::finalize()`, `PurchaseInvoiceService::finalize()`) and checking out held POS carts are **blocked** if any variant/product became inactive. Inactive customer/shipping destination on held POS carts displays an inline Alpine warning and blocks checkout until replaced or cleared.
- **Returns on Active Stores (Option A Warnings):** Never blocked for deactivated products/variants/customers/vendors. Instead, inline warning banners on return forms and warning blocks in Finalize Return confirmation modals list the deactivated item(s).
- **Parent `ProductCategory` Deactivation (Non-Cascading):** Hides the inactive parent from POS tabs and new dropdowns without breaking barcode scans on active products inside it; `ProductCategoryForm::parent_id` retains an already-assigned inactive parent on Edit via `->active($record?->parent_id)`.
- **`ForgotPassword`:** Blocks OTP generation and password reset with localized errors (`deletion.account_deactivated`, `deletion.store_deactivated`, `app.suspended_msg`).
- **Shared Entities (`Brand`, `Customer`, `Vendor` — Option A+):** Store Managers may View, Create (forced `is_active = true`), and Edit details; Company-Level users exclusively own Delete and `is_active` toggling across UI (`SafeActiveToggle` / `SafeActiveToggleColumn`), `SafeDeletionService`, and `ProtectsSharedEntityActiveStatus`.
- **`ProductResource` Closed-Store UX (Option B):** `EditProduct` stays accessible in explicit read-only mode (disabled form, hidden Save button, `StoreClosedCallout::forProduct()`, read-only `VariantsRelationManager` keeping `viewHistory` and `SafeDeleteAction` enabled).

---

## 3. Effective Active Status (`HasActiveStatus`), Eager Loading & Status Hints

### 3.1 `App\Models\Concerns\HasActiveStatus`
Strictly applied to the **12 models with a persisted `is_active` column** (read/query-only; all mutations go through `SafeDeletionService`):
- **Instance helpers:** `isActive(): bool`, `isInactive(): bool`, `isEffectivelyActive(): bool`, `isEffectivelyInactive(): bool`.
- **Query scopes:** `active(?int $includeId = null)`, `inactive()`, `effectivelyActive(?int $includeId = null)` (qualifying columns to avoid join ambiguity and wrapping `$includeId` OR-clauses cleanly in parentheses).
- **Template-method hook:** `protected function applyEffectiveActiveConstraints(Builder $query): void {}` invoked inside `effectivelyActive()`.
  - **1-level models (6):** `Company`, `Plan`, `Store`, `Brand`, `Customer`, `Vendor` — inherit defaults directly.
  - **2-level models (5):** `Product`, `ProductCategory`, `ShippingDestination`, `InvoiceExtraItemPreset`, `User` — override `isEffectivelyActive()` and `applyEffectiveActiveConstraints()` (`User` checks `store_id IS NULL OR store.is_active = true`).
  - **3-level model (1):** `ProductVariant` — checks `store.is_active && product.is_active && variant.is_active` (replacing the removed 2-level `isFullyActive()`).

### 3.2 Eager Loading & Contextual Table Hints
- Store-owned tables eager-load `with('store')` via `modifyQueryUsing()` across `ProductsTable`, `ProductCategoriesTable`, `ShippingDestinationResource`, `InvoiceExtraItemPresetsTable`, `AttributeResource`, `UnitOfMeasuresTable`, `UsersTable`, `PurchaseInvoicesTable`, `PurchaseReturnsTable`, and `StoresTable` (active managers).
- `BarcodeLookupService`, `ManagesPosStoreAndCatalog`, `HandlesPosCheckoutAndDrafts`, and `PosCheckoutService` eager-load `store` to prevent N+1 queries during `isEffectivelyActive()` evaluation.
- Tables display subtle secondary badges when raw `is_active = true` is overridden by an inactive ancestor:
  - *"Store Closed"* across `ProductsTable`, `VariantsRelationManager`, `ProductCategoriesTable`, `ShippingDestinationResource`, `InvoiceExtraItemPresetsTable`, and `UsersTable`.
  - *"Product Inactive"* on `VariantsRelationManager` when `store.is_active && ! product.is_active && variant.is_active`.

---

## 4. Frozen-Store Write Guard & Concurrency Layer

```mermaid
flowchart TD
    Write["Model INSERT / UPDATE"] --> Hook{"BelongsToStore / Child Hook"}
    Hook -->|"creating (after store_id auto-fill)"| GC["ActiveStoreGuard::guardCreatingModel()"]
    Hook -->|"updating"| GU["ActiveStoreGuard::guardUpdatingModel()"]
    Hook -->|"child saving (9 tables)"| GCh["ActiveStoreGuard::guardChildModel()"]

    GU -->|"User"| UserRule["Allow remember_token-only & existing closed-store edits; block store change to/from inactive"]
    GU -->|"Non-User"| Immute["assertStoreWasNotChanged() (check original & new store)"]

    GC & Immute & GCh --> Bypass{"isBypassed()?"}
    Bypass -->|"Yes (SeedDefaultStoreCatalogSettingsAction)"| Allow["Allow Write"]
    Bypass -->|"No"| Check["isStoreActive() via hidden Context cache (respects BelongsToCompany)"]
    Check -->|"true"| Allow
    Check -->|"false"| Throw["DeletionException::inactiveStoreOperationNotAllowed()"]
    Throw --> UI["HandlesBusinessLogicExceptions -> Danger Notification (no 500)"]
    StoreEvt["Store::saved / Store::deleted"] -.-> Forget["ActiveStoreGuard::forget(store_id)"]
```

### 4.1 `App\Support\ActiveStoreGuard`
Stateless, **Laravel Octane-safe** guard class backing all frozen-store write checks:
- `withoutGuard(Closure $callback): mixed` / `isBypassed(): bool` — hidden `Context` flag (`bypass_active_store_guard`), always restored via `try`/`finally`.
- `isStoreActive(int $storeId): bool` — caches per-store boolean under hidden `Context` key `store_active:{$storeId}` and queries `Store::query()->whereKey($storeId)->value('is_active')` **respecting `BelongsToCompany`** (no `withoutGlobalScopes()`, failing closed as `false` for missing or foreign-company stores).
- `forget(int $storeId): void` — invalidates only that store's hidden `Context` entry; invoked automatically by `Store::saved()` and `Store::deleted()`.
- `assertStoreIsActive(int $storeId): void` — throws `DeletionException::inactiveStoreOperationNotAllowed()` when inactive.
- `isRecordFrozenByClosedStore(?Model $record): bool` — single shared write-freeze predicate consumed by `SafeActiveToggle` and `SafeActiveToggleColumn` (exempts `null`, `Store`, `User`, and records with `null` `store_id`; reads eager-loaded `store` with **0 SQL queries**, falling back to `Context`-cached `isStoreActive()`).
- `guardCreatingModel(Model $model): void` / `guardUpdatingModel(Model $model): void` / `assertStoreWasNotChanged(...)` — cleanly split create vs. update rules and `store_id` immutability.
- `guardChildModel(Model $child, BelongsTo $parentRelation): void` — single scalar `store_id` lookup on the parent **respecting global scopes**; fails closed with `DeletionException::unauthorizedManagement()` if parent is missing/inaccessible, then calls `assertStoreIsActive()`.

### 4.2 `App\Models\Concerns\BelongsToStore`
- **`creating`:** auto-fills `store_id` for store-level users (guarded against cross-company leakage), then calls `ActiveStoreGuard::guardCreatingModel()`.
- **`updating`:** calls `ActiveStoreGuard::guardUpdatingModel()` (zero duplicate execution on `INSERT`).
- **`withoutActiveStoreGuard(Closure $callback): mixed`:** thin convenience wrapper over `ActiveStoreGuard::withoutGuard()`.
- **`filterByStore(Builder $query, ?int $storeId): Builder`:** qualifies `store_id` (`$query->qualifyColumn('store_id')`) and **fails closed** with pure Eloquent `$query->whereKey([])` (`0 = 1`) when `$storeId` is `null` or `0`, eliminating all `whereRaw('1 = 0')` calls across `app/`.

> [!IMPORTANT]
> **Why Backend `store_id` Immutability Is Mandatory:** Disabling `store_id` in Filament forms is presentation-level only. Enforcing `assertStoreWasNotChanged()` in `ActiveStoreGuard` prevents: (1) accidental cross-store moves from future services/APIs/forms that omit `->disabled()`, (2) tampered Livewire/HTTP payloads, and (3) escaping a frozen store via `Inactive Store A -> Active Store B` (checking `$originalStoreId` before `$currentStoreId`).

### 4.3 Child Table Guards & Transactional Services
- **9 child models without `BelongsToStore`:** `ProtectsFinalizedDocumentItem` (typed as `Model&FinalizableDocumentItem`) and `AttributeValue` delegate `saving` to `ActiveStoreGuard::guardChildModel()`. `ProtectsFinalizedDocumentItem::deleting()` blocks deleting items under finalized parent documents.
- **`SeedDefaultStoreCatalogSettingsAction`:** wrapped in `BelongsToStore::withoutActiveStoreGuard(...)` so creating a new `Store` with `is_active = false` succeeds cleanly.
- **`InventoryService::recordMovement()`:** calls `SafeDeletionService::make()->assertStoreIsActive((int) $storeId)` inside its transaction (`sharedLock()`).
- **`CashShiftService::openShift()`:** locks store with `Store::query()->whereKey($storeId)->sharedLock()->first()`; throws `ModelNotFoundException` if missing/foreign tenant and `DeletionException::inactiveStoreOperationNotAllowed()` if inactive.
- **`SafeDeletionService::activate()` / `deactivate()`:** call `assertStoreIsActive()` (`sharedLock()`) for store-owned non-`User` records.
- **`SaleInvoiceService::finalize()` / `PurchaseInvoiceService::finalize()`:** assert active store (`sharedLock()`) and active variant/product on all line items.
- **`PosCheckoutService`:** enforces `assertStoreIsActive()` on `holdCart()`, and `assertActiveCustomerAndShippingDestination()` inside `saveDraftInvoice()`.

---

## 5. Reusable Filament UI Controls, Exception Handling & Closed-Store UX

| Component | Path | Responsibility |
|---|---|---|
| **`SafeActiveToggleColumn`** | [SafeActiveToggleColumn.php](file:///d:/Herd/markt_pos/app/Filament/Tables/Columns/SafeActiveToggleColumn.php) | Inline table toggle across **8 tables** (`BrandResource`, `CustomersTable`, `VendorsTable`, `ProductsTable`, `VariantsRelationManager`, `ProductCategoriesTable`, `ShippingDestinationResource`, `InvoiceExtraItemPresetsTable`). Uses `getDefaultName(): ?string { return 'is_active'; }`, overrides `isDisabled()` and `getTooltip()` directly (narrowing `Model\|array\|null` via `resolveModelRecord()`) so caller rules compose without bypassing governance, delegates closed-store checks to `ActiveStoreGuard::isRecordFrozenByClosedStore()`, routes mutations through `SafeDeletionService`, and snaps back UI state on `DeletionException`. |
| **`SafeActiveToggle`** | [SafeActiveToggle.php](file:///d:/Herd/markt_pos/app/Filament/Forms/Components/SafeActiveToggle.php) | Form toggle across **8 catalog/partner forms** + `CreateStore` & `CreateUser`. Uses `getDefaultName(): ?string { return 'is_active'; }`, optional `->companyLevelOnly()` (used only on `StoreSchema`; `CompanyWideSharedEntity` auto-detection covers `Brand`, `Customer`, and `Vendor`), overrides `isHidden()`, `isDehydrated()`, and `isDisabled()` directly so caller rules like `visibleOn('create')` compose safely against tampered payloads, and delegates closed-store disable + helper override to `ActiveStoreGuard::isRecordFrozenByClosedStore()`. |
| **`SafeToggleActiveAction`** | [SafeToggleActiveAction.php](file:///d:/Herd/markt_pos/app/Filament/Actions/SafeToggleActiveAction.php) | Confirmation action (`getDefaultName(): ?string { return 'toggleActive'; }`) used across **`EditUser`, `UsersTable`, `EditStore`, and `StoresTable`**. Dynamic label/icon/color from `$record->getAttribute('is_active')`, `requiresConfirmation()`, delegates to `SafeDeletionService`, rolls back via `Halt::rollBackDatabaseTransaction(true)` on `DeletionException`, refreshes `$record`, auto-calls `$livewire->refreshFormData(['is_active'])` on `EditRecord` pages, and enforces `->authorize(...)` alongside `->visible(...)` on Store actions. |
| **`StoreClosedCallout`** | [StoreClosedCallout.php](file:///d:/Herd/markt_pos/app/Filament/Schemas/Components/StoreClosedCallout.php) | Reusable contextual warning callout with 4 factory methods (`forProduct()`, `forDocument()`, `forInactiveStore()`, `forClosedStoreUser()`) wired across **7 schemas** (`ProductForm`, `SaleInvoiceForm`, `PurchaseInvoiceForm`, `SaleReturnInvoiceForm`, `PurchaseReturnForm`, `StoreSchema`, `UserForm`). `SafeDeleteAction` intentionally remains visible on closed stores so `SafeDeletionService` owns deletion policy. |
| **`HandlesBusinessLogicExceptions`** | [HandlesBusinessLogicExceptions.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/HandlesBusinessLogicExceptions.php) | Uses Livewire 3's `exceptionHandlesBusinessLogicExceptions()` trait hook across **all 12 `Create*`/`Edit*` pages**, **all 6 modal `List*`/`Manage*` pages** (`ListAttributes`, `ListInvoiceExtraItemPresets`, `ListProductCategories`, `ListProducts`, `ManageShippingDestinations`, `ListUnitOfMeasures`), and `VariantsRelationManager`. Catches `BusinessLogicException` from anywhere in the lifecycle (including `saveRelationships()` inside `getState()` and modal actions under `CompanyPanelProvider::databaseTransactions()`), sends a danger `Notification`, calls `$stopPropagation()`, and keeps modals open with clean rollback. |

### Additional UI Guards & Dead-Page Cleanup
- **`EditStore` & `EditUser`:** `SafeActiveToggle` is `visibleOn('create')`, and `mutateFormDataBeforeSave()` strips `is_active` for defense-in-depth (`StoreSettingsPage` also strips `is_active`); status transitions go exclusively through `SafeToggleActiveAction`.
- **11 unmounted/dead pages removed:** `Attributes/Pages/{Create,Edit}Attribute`, `InvoiceExtraItemPresets/Pages/{Create,Edit}InvoiceExtraItemPreset`, `ProductCategories/Pages/{Create,Edit}ProductCategory`, `Products/Pages/CreateProduct` *(kept mounted `EditProduct`)*, `UnitOfMeasures/Pages/{Create,Edit}UnitOfMeasure`, and `Vendors/Pages/{Create,Edit}Vendor`.
- **`VariantsRelationManager`:** disables all 3 non-`is_active` `ToggleColumn`s (`retail_is_price_negotiable`, `wholesale_is_price_negotiable`, `wholesale_enabled`) and hides/disables `adjustStock`/`CreateAction`/`EditAction` when owner store is inactive (keeping `viewHistory` and `SafeDeleteAction` enabled). `adjustStock()` keeps its custom-title `InsufficientStockException` catch with `Halt::rollBackDatabaseTransaction(true)`.
- **`FinalizeDocumentAction`:** requires `($record->store?->is_active ?? true)`.
- **Closed-store draft `Edit*` documents** (`EditSaleInvoice`, `EditPurchaseInvoice`, `EditSaleReturnInvoice`, `EditPurchaseReturn`): redirect to `View` in `mount()`.

---

## 6. Historical Audit-Trail Isolation & Return-Flow Rules

### 6.1 Multi-Tenant Audit-User Relations
All **12** audit-user `BelongsTo` relations across 7 models use `->withoutGlobalScope('store')` (never `->withoutGlobalScopes()`), keeping `BelongsToCompany` SQL isolation intact while retaining deactivated and company-level users across **6 tables / 9 `SelectFilter`s**:
- `SaleInvoice`: `createdBy()`, `finalizedBy()`
- `SaleReturnInvoice`: `createdBy()`, `finalizedBy()`
- `PurchaseInvoice`: `createdBy()`, `finalizedBy()`
- `PurchaseReturn`: `createdBy()`, `finalizedBy()`
- `CashShift`: `user()`, `closedBy()`
- `CashMovement`: `user()`
- `InventoryMovement`: `user()`

### 6.2 Return Flows & `App\Filament\Helpers\ReturnInactiveItemHelper`
- **Active-store returns with inactive entities:** Allowed. Inherited disabled `customer_id`/`vendor_id` selects on `SaleReturnInvoiceForm` and `PurchaseReturnForm` bypass `->active()`.
- **Inactive-store return blocking:** `HandlesPosSaleReturns` eager-loads `store:id,name_en,name_ar,is_active` and blocks closed-store invoices; both return forms reject closed-store invoices on `invoice_number_input` lookup and `mount()` (`?original_invoice_id=X`); `create_return` (guarded with `authorize('create_sale_return')`, `! $record->isFullyReturned()`, and `$record->store?->is_active`) and `returnItems` (guarded with `$record->store?->is_active`) hide on closed stores.
- **[ReturnInactiveItemHelper.php](file:///d:/Herd/markt_pos/app/Filament/Helpers/ReturnInactiveItemHelper.php):**
  - `inactiveItemNamesForDocument(SaleReturnInvoice | PurchaseReturn $document): array` — uses `loadMissing('items.variant.product')` to inspect persisted return drafts.
  - `inactiveItemNamesFromFormItems(array $items): array` — skips rows with `quantity <= 0` (matching return `afterValidate()`), filters inactive variants/products directly in SQL (never hydrating active records), and deduplicates by variant ID.
  - Shared `collectInactiveVariantNames()` helper uses `HasActiveStatus::isInactive()`.
  - `formatModalDescriptionWithWarnings()` centralizes escaped amber warning-box HTML shared by `SaleReturnInvoiceForm::finalizeModalDescription()` and `PurchaseReturnForm::finalizeModalDescription()`.
  - Both return forms wrap lookups in a per-`configure()` Octane-safe `$inactiveItemNamesCache` closure so `Callout::visible()` and `Callout::description()` share **1 SQL query per render**.

---

## 7. POS Terminal, Cross-Store Dropdown Lockdown, Filters & Auth Hardening

- **POS Terminal & `HeaderCashShiftSwitcher`:**
  - All 4 single-store active checks (`InteractsWithPosExecution`, `ManagesPosStoreAndCatalog`, `HeaderCashShiftSwitcher`) delegate to `ActiveStoreGuard::isStoreActive()`.
  - `refreshStoreContext()` clears `$this->storeId = null` when the selected store becomes inactive (for both Store-Level and Company-Level users), and **auto-selects and persists the sole active store** when `$this->user->isCompanyLevel() && ! $this->storeId && $storesCollection->count() === 1`.
  - `pos-terminal.blade.php` uses reactive Alpine getter `canSwitchStore` (`this.stores.some(s => s.id !== this.storeId)`).
  - `ManagesPosStoreAndCatalog::paginatedVariants()` returns `new LengthAwarePaginator([], 0, $this->perPage ?? 10)` with **0 SQL queries** when `$this->storeId` is `null`.
  - `HandlesPosCheckoutAndDrafts::getExtraItemPresets()` checks `$this->hasActiveStore()`; `PosTerminal/Validation.php` validates active `customer_id`/`shipping_destination_id` and exposes `customer_is_active`/`shipping_destination_is_active` flags on held-cart rehydration.
- **Back-Office Forms & Store-Scoped Selects:**
  - `SaleInvoiceForm` & `PurchaseInvoiceForm`: guard null `$get('store_id')` in `product_search`, filter by `->effectivelyActive()`, and guard `addVariantToInvoice()` with `$variant->isEffectivelyActive()`.
  - All 4 invoice/return forms load `InvoiceExtraItemPreset` options reactively via `$get('../../store_id')` + `->effectivelyActive()->filterByStore(...)`.
  - `store_id` is disabled on Edit across all store-owned forms (`ProductForm`, `ProductCategoryForm`, `ShippingDestinationResource`, `InvoiceExtraItemPresetForm`, `AttributeResource`, `UnitOfMeasureForm`, `SaleInvoiceForm`, `PurchaseInvoiceForm`).
  - Dependent selects (`ProductForm::category_id`, `ProductCategoryForm::parent_id`, `SaleInvoiceForm::shipping_destination_id`) resolve store via a local Octane-safe `$resolveStoreId` closure (`$get('store_id') ?: $record?->store_id ?: $user->store_id`), clear stale values on store change, query via fail-closed `filterByStore($storeId)`, and **disable with `__('app.select_store_first')` placeholder & helper text** until a store is selected (Store-Level users start enabled immediately).
  - `VariantsRelationManager` scopes `uom_id`, `attribute_id`, and table filters to `$ownerRecord->store_id`.
  - `StoresTable::managers` badge and `UsersRelationManager::AssociateAction` enforce `active()` (and `UsersRelationManager` uses `$query->whereKey([])` when unauthorized/closed).
- **Filters, Auth & Translations:**
  - `TernaryFilter::make('is_active')` enabled across `CustomersTable`, `BrandResource`, `ShippingDestinationResource`, `InvoiceExtraItemPresetsTable` *(plus `SelectFilter::make('store_id')`)*, and `UsersRelationManager`.
  - `ForgotPassword` blocks inactive users, suspended companies (non-SuperAdmin), and closed-store staff in both `identifyUser()` and `request()`.
  - Resource-isolated EN/AR keys added in `lang/{en,ar}/{deletion,pos,sale_return,purchase_return,product_category,shipping}.php`.

---

## Part II — Architectural Decision Log (`ADR-1` to `ADR-19`)

## 8. Historical Decision Log (Context, Options, Decisions, Rejected Alternatives & Consequences)

| ID | Decision Area | Context | Options Considered | Chosen Option & Why | Rejected Options & Why | Consequences & Guardrails |
|---|---|---|---|---|---|---|
| **ADR-1** | Store active-status caching (`ActiveStoreGuard`) | `isStoreActive()` runs dozens of times per invoice/POS write; must stay Octane-safe and reflect mid-request flips immediately. | (A) `static` array cache<br>(B) Laravel `once()` helper<br>(C) Hidden `Context` (`store_active:{id}`) + `Store::saved()`/`deleted()` invalidation | **(C) Hidden `Context` + `ActiveStoreGuard::forget()`:** Flushed automatically between Octane worker ticks, never serialized to logs/jobs, and surgically invalidated per store ID. | (A) Leaks memory & stale state across Octane ticks.<br>(B) Cannot invalidate one store ID mid-request without flushing unrelated caches; adds `ReflectionClosure` overhead. | Transactional services (`SafeDeletionService`, `CashShiftService`, `InventoryService`) must still run uncached `sharedLock()` checks inside `DB::transaction()`. |
| **ADR-2** | Global scopes inside `ActiveStoreGuard::isStoreActive()` | Initial draft used `->withoutGlobalScopes()` on `Store::query()`. | (A) Keep `->withoutGlobalScopes()`<br>(B) Nested per-tenant `Context` key<br>(C) Remove `->withoutGlobalScopes()` with flat `store_active:{id}` key & fix tenant-inconsistent factories/tests | **(C) Respect `BelongsToCompany` + flat `Context` key:** Normal HTTP requests are single-tenant, so foreign-company/missing stores fail closed as `false`. Fixed 11 nested factories (lazy closures) and 4 fixture-order tests. | (A) Violates `rules-4.md` global-scope standard.<br>(B) Over-engineers production code solely for PHPUnit `actingAs()` switching. | Never re-add `->withoutGlobalScopes()` here; keep factories inheriting `company_id`/`store_id` lazily. |
| **ADR-3** | `BelongsToStore` event lifecycle & `store_id` immutability | Originally registered `creating` + `saving`, running guard logic twice on every `INSERT` and mixing immutability with active checks. | (A) Keep `creating` + `saving`<br>(B) Switch to `creating` + `updating` + extract `assertStoreWasNotChanged()` | **(B) `creating` + `updating` + `assertStoreWasNotChanged()`:** `CREATE` runs auto-fill then `guardCreatingModel()` once; `UPDATE` runs `guardUpdatingModel()` once (`$model->exists` guaranteed `true`). | (A) Ambiguous and ran duplicate work on every `INSERT`. | Every non-`User` `BelongsToStore` model enforces `store_id` immutability automatically; `Inactive -> Active` escape payloads always throw `inactiveStoreOperationNotAllowed()`. |
| **ADR-4** | Child model store guards (`ProtectsFinalizedDocumentItem` & `AttributeValue`) | Both duplicated a `$parentIds`/`array_unique()`/`foreach` loop with `->withoutGlobalScopes()` to guard hypothetical parent-FK reassignment. | (A) Keep reassignment loop<br>(B) Single-parent lookup + immutability check<br>(C) Pure single-parent lookup via `ActiveStoreGuard::guardChildModel()` respecting global scopes | **(C) `guardChildModel()`:** Child rows are never moved between parent documents or attributes in this app. One shared scalar lookup respecting global scopes, failing closed with `unauthorizedManagement()` if inaccessible. | (A) Over-engineered dead loop + bypassed global scopes.<br>(B) Extra check declined as unnecessary with no move feature. | If parent reassignment is ever introduced in a future feature, add the immutability check and tests in that PR. |
| **ADR-5** | Active trait naming & inheritance (`HasActiveStatus`) | Legacy `HasActiveScope` lacked `isActive()`, `isInactive()`, `isEffectivelyInactive()`, and `inactive()`, duplicating `whereHas` across 6 multi-level models. | (A) Keep `HasActiveScope`<br>(B) Separate `InheritsStoreActiveStatus` trait<br>(C) Rename to `HasActiveStatus` + `applyEffectiveActiveConstraints()` template method | **(C) `HasActiveStatus` template method:** Unifies all instance/scope helpers cleanly on models with an `is_active` column, eliminates `Company::isActive()`, `ProductCategory::notActive()`, and `ProductVariant::isFullyActive()`. | (B) Causes trait method collisions and reduces flexibility as hierarchies diverge. | Only apply `HasActiveStatus` to models with a persisted `is_active` column; never override `$model->is_active` with an accessor. |
| **ADR-6** | Handling `DeletionException` in Filament Create/Edit pages | Mid-tab store deactivation + **Save as Draft** on `EditSaleInvoice` threw a 500 because Filament v4 calls `$this->form->saveRelationships()` inside `getState()` *before* `handleRecordUpdate()`. | (A) Override `create()`/`save()` directly<br>(B) Keep `handleRecordCreation()`/`handleRecordUpdate()` wrappers<br>(C) Rename to `HandlesBusinessLogicExceptions` using Livewire 3's `exceptionHandlesBusinessLogicExceptions()` hook | **(C) Livewire 3 trait exception hook:** Single stateless trait catches `BusinessLogicException` from *anywhere* in the page lifecycle (including `saveRelationships()`), dispatches danger `Notification`, calls `$stopPropagation()`, and prevents 500s. | (A) Couples to Filament signatures & exposes wrong methods across page types.<br>(B) Misses `saveRelationships()` inside `getState()`. | On `Create*` pages, `HandlesBusinessLogicExceptions` still clears `$this->record = null` safely alongside `SavesAndFinalizesDocument` (mutually exclusive paths). |
| **ADR-7** | Closed-store UI callouts & Delete button visibility | Product edit page showed *"Read-Only Mode"* while keeping the red Delete button visible; other closed-store pages lacked contextual notices. | (A) Hide `SafeDeleteAction` on closed stores<br>(B) Keep `SafeDeleteAction` visible + create reusable `StoreClosedCallout` with context-specific EN/AR copy | **(B) `StoreClosedCallout` + keep `SafeDeleteAction`:** Four factory methods (`forProduct()`, `forDocument()`, `forInactiveStore()`, `forClosedStoreUser()`) wired into all 7 schemas with accurate copy (*"Store Closed — Editing Disabled"* for products). | (A) Duplicates deletion policy in UI and blocks valid cleanup of unused closed-store records. | `SafeDeletionService` stays the single authority for deleting unused records on closed stores. |
| **ADR-8** | POS & `HeaderCashShiftSwitcher` active-store checks + empty catalog | 4 single-store checks ran raw `Store::query()` (duplicate DB queries on POS writes); `paginatedVariants()` used `whereRaw('1 = 0')->paginate(...)`. | (A) Blanket Livewire `hydrate()` block<br>(B) Keep raw `Store::query()` & `whereRaw('1 = 0')`<br>(C) Unify on `ActiveStoreGuard::isStoreActive()` + keep `runPosAction()`/`runPosRpc()` + empty `LengthAwarePaginator` | **(C) Unified `ActiveStoreGuard` + zero-query paginator:** Warms `Context` once per action, preserves `requireStore: false` opt-out (`changeStore`, `switchLocale`) and structured `RpcResponse` errors, and returns 0-query empty pagination when `$this->storeId` is `null`. | (A) Locks admins out of switching stores/locale and breaks `RpcResponse` envelopes.<br>(B) Duplicate SQL queries & hacky `1 = 0` pagination. | All new single-store active checks outside transactional locks should call `ActiveStoreGuard::isStoreActive()`. |
| **ADR-9** | POS single-store lockout for Company-Level users | Dropdown checked `$wire.storeList.length > 1`, trapping a Company Admin with 1 active store and `storeId === null` on *"Select Branch"*. | (A) Fix dropdown condition only<br>(B) Auto-select sole active store + `canSwitchStore` Alpine getter | **(B) Auto-select + `canSwitchStore`:** `refreshStoreContext()` auto-selects and persists the sole active store when `! $this->storeId && $storesCollection->count() === 1`; UI checks `this.stores.some(s => s.id !== this.storeId)`. | (A) Forces an unnecessary extra click every session for single-branch companies. | Multi-branch companies still prompt explicit store selection; deleting/deactivating the selected store cleanly falls back. |
| **ADR-10** | Duplicate customer/shipping active check in `PosCheckoutService` | Check exists both in `PosTerminal\Validation` and inline in `PosCheckoutService::saveDraftInvoice()`. | (A) Remove from `PosCheckoutService`<br>(B) Keep inline<br>(C) Keep in service layer & extract `assertActiveCustomerAndShippingDestination()` | **(C) Extracted service helper:** `PosCheckoutService` must enforce invariants for *all* callers (direct calls, future APIs, jobs, tests), not just Livewire UI. | (A) Breaks service-layer defense-in-depth.<br>(B) Leaves `saveDraftInvoice()` cluttered. | Keeps service boundaries trustworthy independently of UI validation. |
| **ADR-11** | Super Admin / SaaS System Admin scope | Super Admin panel and SaaS billing are not built yet; edge-case handling added noise across guards and reviews. | (A) Engineer full Super Admin branches now<br>(B) Defer out of scope (codified in `rules-4.md`) | **(B) Deferred out of scope:** Keep all work strictly focused on Company-Level and Store-Level tenant workflows (leaving existing baseline hooks intact). | (A) Premature complexity and wasted effort before core market validation. | Revisit in a dedicated future sprint once core tenant/store workflows ship. |
| **ADR-12** | Guard class naming (`ActiveStoreGuard`) | `StoreActiveGuard` read awkwardly in prose and call sites across 12 files. | (A) Keep `StoreActiveGuard`<br>(B) Rename to `ActiveStoreGuard` (+ `withoutActiveStoreGuard`, `bypass_active_store_guard`) | **(B) `ActiveStoreGuard`:** Reads naturally as a guard asserting an active store; renamed cleanly via `git mv` with zero stale references. | (A) Awkward wording for future contributors. | Consistent naming across `app/Support/`, `BelongsToStore`, and tests. |
| **ADR-13** | Placement of `isRecordFrozenByClosedStore()` | `SafeActiveToggle` and `SafeActiveToggleColumn` duplicated identical `isOwnedByClosedStore()` helpers (with the `User` exemption). | (A) Move onto `BelongsToStore` trait<br>(B) Centralize on `ActiveStoreGuard::isRecordFrozenByClosedStore()` | **(B) `ActiveStoreGuard`:** A `User` genuinely belongs to a closed store (`UsersTable`, `StoreClosedCallout`, `ApplyTenantScopes`, `ForgotPassword`); the `User` exemption is strictly a write-freeze policy rule. | (A) Mixes write-freeze policy into a relationship trait and misrepresents `User`'s domain state. | Zero duplicated helpers; reads eager-loaded `store` with 0 SQL queries or falls back to `Context`-cached `isStoreActive()`. |
| **ADR-14** | Idiomatic Filament v4 toggle APIs & composability | Custom `make(?string $name = 'is_active')` overrides were redundant; `setUp()` `->disabled()`/`->tooltip()` could be overridden by callers; `CustomerForm` passed redundant `->companyLevelOnly()`. | (A) Keep `make()` overrides & `setUp()` closures<br>(B) Add governance-bypass flag<br>(C) Use `getDefaultName()`, override `isDisabled()`/`getTooltip()` directly, drop redundant `CustomerForm::companyLevelOnly()` | **(C) Idiomatic Filament v4 hooks + strict composition:** `Field::make()`/`Column::make()` already delegate `null` to `getDefaultName()`. Overriding `isDisabled()`/`getTooltip()` (narrowing `Model\|array\|null` via `resolveModelRecord()`) prevents `->disabled(false)` from bypassing governance. `Select::getCreateOptionAction()` binds `Customer::class` automatically via `->relationship()`. | (A) Redundant boilerplate & silent governance bypass risk.<br>(B) Backend still enforces governance; use native `ToggleColumn` if an ungoverned switch is ever needed. | Callers may safely chain extra `->disabled(...)` or `->tooltip(...)` rules without ever weakening closed-store or Company-Level locks. |
| **ADR-15** | Unmounted/dead Filament Create/Edit pages | 11 resource `Create*`/`Edit*` pages were unlinked from `getPages()` and only exercised by outdated tests. | (A) Keep unmounted pages<br>(B) Delete all 11 dead pages + migrate 6 test files to real mounted `List*` modal actions | **(B) Delete & migrate tests:** Removes dead maintenance surface and aligns test coverage with real user modal CRUD flows. | (A) Dead code silently drifts out of sync with live UI. | All single-page modal resources now have only their real mounted pages (`EditProduct` kept because it is mounted). |
| **ADR-16** | Modal `CreateAction`/`EditAction` exception handling | Modal pages wrapped `CreateAction`/`EditAction` with `->using(...)` try/catch blocks, bypassing native Filament relationship/pivot persistence and missing `saveRelationships()`/`->after()`. | (A) Keep `->using(...)` overrides<br>(B) Apply `HandlesBusinessLogicExceptions` on all 6 modal `List*`/`Manage*` pages + `VariantsRelationManager` | **(B) `HandlesBusinessLogicExceptions` everywhere:** `CompanyPanelProvider` enables `->databaseTransactions()` globally and `InteractsWithActions::callMountedAction()` rolls back and keeps the modal open before re-throwing to Livewire. | (A) Duplicates boilerplate, diverges from Filament's native `CreateAction::using()`, and misses `saveRelationships()`. | Modal actions preserve full native Filament persistence. `VariantsRelationManager::adjustStock` keeps its custom-title `InsufficientStockException` catch with `Halt::rollBackDatabaseTransaction(true)`. |
| **ADR-17** | Fail-closed `filterByStore(?int)` & dependent select UX | `ProductForm`, `ProductCategoryForm`, and `SaleInvoiceForm` repeated `if (! $storeId) { return $query->whereRaw('1 = 0'); }`, leaving empty clickable dropdowns before store selection. | (A) Keep raw `whereRaw('1 = 0')`<br>(B) Make `BelongsToStore::filterByStore(?int)` fail closed with `$query->whereKey([])` + disable selects with `select_store_first` UX | **(B) Pure Eloquent fail-closed + guided disabled UX:** `whereKey([])` compiles to `0 = 1`, qualifies `store_id`, and eliminates all `whereRaw('1 = 0')` under `app/` (incl. `UsersRelationManager`). Disabling `category_id`, `parent_id`, and `shipping_destination_id` with `__('app.select_store_first')` gives immediate feedback. | (A) Raw SQL repetition and confusing empty clickable selects. | Passing `null`/`0` to `filterByStore()` can never leak cross-store rows; Store-Level users start enabled immediately. |
| **ADR-18** | Reusable `SafeToggleActiveAction` | Identical ~35-line `Action::make('toggleActive')` confirmation blocks were duplicated in 4 places (`EditUser`, `UsersTable`, `EditStore`, `StoresTable`), and Store actions missed `->authorize(...)`. | (A) Leave 4 duplicated closures<br>(B) Extract `App\Filament\Actions\SafeToggleActiveAction` | **(B) `SafeToggleActiveAction`:** Centralizes label/icon/color/confirmation/`SafeDeletionService`/rollback/`refresh()`/auto `EditRecord::refreshFormData(['is_active'])` in one Octane-safe class and adds `->authorize(...)` on Store actions. | (A) Drift risk and missing `authorize()` on Store actions. | Any future high-impact entity needing confirmation-gated activate/deactivate reuses `SafeToggleActiveAction::make()`. |
| **ADR-19** | `ReturnInactiveItemHelper` namespace & optimizations | Lived in `App\Support` despite being 100% Filament-facing; warned on `quantity <= 0` rows; hydrated active variants; queried twice per render; duplicated modal warning HTML. | (A) Leave in `App\Support` as-is<br>(B) Move to `App\Filament\Helpers`, skip `quantity <= 0`, filter inactive rows in SQL, memoize per `configure()`, and extract `formatModalDescriptionWithWarnings()` | **(B) Relocate & optimize in `App\Filament\Helpers`:** Matches `BarcodeScannerInput` and `main.php`, keeps `App\Support` for cross-layer domain utilities, eliminates false warnings on zeroed rows, cuts hydration and duplicate render queries (without `once()`), and centralizes escaped warning HTML. | (A) Wrong namespace, false warnings on `qty = 0`, duplicate queries & HTML. | Keeps return warning behavior consistent across all 10 Sale Return & Purchase Return entry points. |

---

## Part III — Deferred Work & Coordination Notes

## 9. Next Tasks & Out-of-Scope Boundaries

1. **Disable User Transfers Between Stores (MVP — Next):** Execute [implementation_plan_disable_user_transfer_mvp.md](file:///d:/Herd/markt_pos/.z/implementation_plan_disable_user_transfer_mvp.md) (block `Store A -> Store B` & `Store A -> null`, restrict `UsersRelationManager::AssociateAction` to unassigned users only, guard `null -> Store` first assignment).
2. **Pre-Existing Cross-Store `products.category_id` Data Audit:** Before removing the 3 temporary `->withoutGlobalScope('store')` calls in `SafeDeletionService` (`checkProductCategory`, `checkShippingDestination`, `checkUnitOfMeasure`), audit and clean any legacy cross-store references created before Phase 2.
3. **Phase 3 Refactors (Deferred):** `HasDisplayLabel` contract and `SafeDeletionService` Strategy Pattern split in [phase_3_deletion_and_ui_refactor_plan.md](file:///C:/Users/ASUS/.gemini/antigravity/brain/3831c288-377e-45be-bf76-4d1c867194c7/phase_3_deletion_and_ui_refactor_plan.md).
4. **Deferred Bonus Polish (Optional):** Guard `SaleReturnInvoiceForm` & `PurchaseReturnForm` `quantity::afterStateUpdated()` when `max_returnable === null` so programmatic `fillForm()` calls cannot clamp `quantity` to `0` before `max_returnable` hydrates.
5. **Super Admin & SaaS Billing / Plan Quotas (Out of Scope — Deferred Last):** `max_stores`, `max_users`, `Company::isSubscriptionValid()`, and the Super Admin panel remain deferred per [rules-4.md](file:///d:/Herd/markt_pos/.agents/rules/rules-4.md).
