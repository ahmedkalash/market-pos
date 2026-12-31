# Safe Deletion & Deactivation Architecture — Complete Rules, Architecture & Decision Log (Phase 1)

> **Last Updated:** 2026-12-31
>
> **Purpose:** This document is the **single source of truth** for the **Safe Deletion & Deactivation Architecture (Phase 1)** across `markt_pos` (covering [srs.md](file:///d:/Herd/markt_pos/.z/srs.md#L504-L506) — Store, User, and Product deletion — plus all dependent catalog, partner, role, ledger, and financial document entities). It explains the current implemented state of the codebase, every contract/trait/service/UI boundary, all concurrency and scoping invariants, and **why** every decision was chosen over rejected alternatives.
>
> **Authority:** Consolidated from the Phase 1 implementation plan and all 2026-12-31 post-review refactors (Refactors 1–13), verified directly against the **live implemented codebase**. Key verified test runs as of 2026-12-31:
> - `tests/Feature/Deletion/` + `CustomerResourceTest` + `ToggleColumnAuthorizationTest`: **`42 passed (533 assertions)`**
> - `tests/Feature/Deletion/` + `StoreResourceTest`: **`38 passed (469 assertions)`**
> - `tests/Unit/DeletionCheckResultTest.php`: **`7 passed`**
> - `tests/Feature/InventoryServiceTest.php`: **`10 passed (52 assertions)`**
> - `tests/Feature/UserManagementTest.php`: **`2 passed (6 assertions)`**
> - Code formatter: `vendor/bin/pint --dirty --format agent` → `{"result":"pass"}`
> - *Note:* The last full parallel suite run (`php artisan test --parallel --processes=12 --compact`) ran right before Refactors 6–13 (`835/836 passed`; the 1 flake was permanently fixed via `e164PhoneNumber()`). Re-run the full parallel suite once Phase 1 review finishes.
>
> **Related Documentation:**
> - [document_lifecycle_and_finalization_rules.md](file:///d:/Herd/markt_pos/.z/doc/document_lifecycle_and_finalization_rules.md) — Back-office document lifecycle, `FinalizableDocument`, `FinalizeDocumentAction`, and `SavesAndFinalizesDocument`.
> - [cash_shift_rules.md](file:///d:/Herd/markt_pos/.z/doc/cash_shift_rules.md) — Cash shift lifecycle and open-shift operational invariants.
> - [sale_invoice_pos_rules.md](file:///d:/Herd/markt_pos/.z/doc/sale_invoice_pos_rules.md) — Back-office Sale Invoices and POS Terminal checkout/held carts.
> - [sale_return_rules.md](file:///d:/Herd/markt_pos/.z/doc/sale_return_rules.md) — Sale Return refund math, quotas, and lifecycle.
> - [tax_and_receipt_settings_rules.md](file:///d:/Herd/markt_pos/.z/doc/tax_and_receipt_settings_rules.md) — Tax snapshot freeze rules (explaining why `products.tax_class_id` stays `SET NULL`).
> - [implementation_plan_disable_user_transfer_mvp.md](file:///d:/Herd/markt_pos/.z/implementation_plan_disable_user_transfer_mvp.md) — Separate MVP plan to safely disable silent store user transfers.
> - [Scoped Roles & Permissions enhancement.md](file:///d:/Herd/markt_pos/.z/Scoped%20Roles%20%26%20Permissions%20enhancement.md) — Separate enhancement separating company/store/shared permissions.
> - [Out of Scope for v1.md](file:///d:/Herd/markt_pos/.z/Out%20of%20Scope%20for%20v1.md) — v2.0+ deferred roadmap.
>
> **For Future Developers & Fresh AI Sessions:** Read **Part II (Historical Decision Log `SD-1`–`SD-22`)** before re-introducing `SoftDeletes`, removing `ON DELETE RESTRICT` foreign keys, re-adding `withoutGlobalScope('store')` to `SafeDeletionService`, replacing `$user->roles()->where(...)->exists()` with cached `$user->isCompanyAdmin()`, removing `ProtectsSharedEntityActiveStatus`, or deleting `isRecordOutsideActorScope()`. Every intentional choice listed there was debated and decided for a concrete technical or business reason — do **not** undo them without explicit approval.

---

## Table of Contents

### Part I — Living Architecture & Operational Rules
1. [Lifecycle Policy, Scope & Explicit Boundaries](#1-lifecycle-policy-scope--explicit-boundaries)
2. [Database Integrity Layer (3 Migrations)](#2-database-integrity-layer-3-migrations)
3. [Domain Contracts, Auto-Booted Model Traits & Exceptions](#3-domain-contracts-auto-booted-model-traits--exceptions)
4. [`SafeDeletionService` Architecture, Scoping & Concurrency Rules](#4-safedeletionservice-architecture-scoping--concurrency-rules)
5. [Access Control, Session Revocation, Observers & Storage Cleanup](#5-access-control-session-revocation-observers--storage-cleanup)
6. [Filament UI Actions, Resource Hardening & Translations](#6-filament-ui-actions-resource-hardening--translations)
7. [Complete Application File Map & Verified PHPUnit Test Coverage](#7-complete-application-file-map--verified-phpunit-test-coverage)

### Part II — Historical Decision Log (`SD-1` to `SD-22`)
8. [Historical Decision Log (Context, Options, Decisions & Rejected Alternatives)](#8-historical-decision-log-sd-1-to-sd-22)

---

## Part I — Living Architecture & Operational Rules

## 1. Lifecycle Policy, Scope & Explicit Boundaries

Phase 1 establishes a unified, defense-in-depth **Safe Deletion & Deactivation Architecture** built on 6 core principles:

1. **Hard Delete Only When Unused:** A record is permanently deleted **only when zero dependent records reference it**. Otherwise deletion is blocked with exact localized blocker counts, and the user is guided to **Deactivate (`is_active = false`)** when eligible. Unused `deleted_at` columns on `products` and `product_variants` are dropped (`SD-1`).
2. **Database Integrity (`ON DELETE RESTRICT`):** Dangerous `CASCADE` and `SET NULL` foreign keys across `stores`, `users`, `product_variants`, `customers`, and `vendors` are upgraded to `RESTRICT` so financial history, stock ledgers, audit attribution, and store-level security boundaries can never be silently wiped or escalated (`SD-2`).
3. **Catalog Metadata Protection:** `ProductCategory`, `Brand`, `Attribute`, and `ShippingDestination` are blocked from deletion while referenced (force Deactivate or detach/reassign first).
4. **Deactivation Safety & Immediate Revocation:** Deactivating a `Store` or `User` is blocked while any open `CashShift` exists (and users cannot self-deactivate or deactivate/demote the last active `company_admin`). Active DB `sessions` are revoked immediately, and panel/Livewire/print access is blocked at middleware level.
5. **Partial Bulk Delete:** Mixed bulk selections delete all safe authorized records and present a single clean summary notification listing any skipped blocked records (`SD-18`).
6. **Company-Wide Shared Entity Governance (Option A+):** `Brand`, `Vendor`, and `Customer` stay company-wide (no `store_id`). Store-level users with permissions may still **View, Create, and edit details** (e.g., typo/phone fixes), while **both Delete and `is_active` toggling** are strictly locked to **Company-Level users only** across Filament UI, `SafeDeletionService`, and the auto-booted `ProtectsSharedEntityActiveStatus` trait (`SD-6`).

### 1.1 Three-Layer Defense-in-Depth Flow

```mermaid
flowchart TD
    UI["Filament UI (SafeDeleteAction / SafeDeleteBulkAction / Deactivate)"] --> ScopeGuard["Actor Scope Guard (isRecordOutsideActorScope)"]
    ScopeGuard -->|"Out of Scope / Unauthorized"| Reject["DeletionException::unauthorizedManagement()"]
    ScopeGuard -->|"Authorized"| Tx["DB::transaction() + lockForUpdate()"]
    Tx --> PreCheck["SafeDeletionService::check(Model, ?User)"]
    PreCheck -->|"Has Blockers"| Halt["Throw DeletionException -> Halt + Rollback Transaction"]
    PreCheck -->|"Zero Blockers (Safe)"| NonFk["Pre-Delete Non-FK Cleanup (sessions, notifications, Store category Spatie media)"]
    NonFk --> Eloquent["$record->delete()"]
    Eloquent --> ModelGuard["Auto-Booted static::deleting Model Traits (FinalizableDocument, FinalizableDocumentItem, ImmutableLedgerRecord)"]
    ModelGuard --> DB["MySQL Foreign Key Safety Net (ON DELETE RESTRICT, errno 1451)"]
    DB -->|"Committed"| Media["Post-Delete File Cleanup (eloquent.deleted / forceDeleted)"]
```

> [!IMPORTANT]
> **Why Pre-Delete Validation Must Run Before `$record->delete()` (Spatie Media Library):**
> Spatie's `InteractsWithMedia` deletes physical files on disk inside Eloquent's `deleting` event — *before* SQL `DELETE` executes. Relying on catching MySQL error `1451` after `$record->delete()` would roll back database rows while leaving physical media files permanently destroyed on disk. Running `SafeDeletionService::check()` **before** `$record->delete()` prevents this corruption vector completely (`SD-3`).

### 1.2 Contracts & Auto-Booted Traits Architecture

```mermaid
classDiagram
    class CompanyWideSharedEntity {
        <<marker interface>>
    }
    class ProtectsSharedEntityActiveStatus {
        <<trait>>
        +bootProtectsSharedEntityActiveStatus()
    }
    class FinalizableDocument {
        <<interface>>
        +isDraft() bool
        +isFinalized() bool
    }
    class ProtectsFinalizedDocument {
        <<trait>>
        +bootProtectsFinalizedDocument()
    }
    class FinalizableDocumentItem {
        <<interface>>
        +parentDocument() BelongsTo
    }
    class ProtectsFinalizedDocumentItem {
        <<trait>>
        +bootProtectsFinalizedDocumentItem()
    }
    class ImmutableLedgerRecord {
        <<marker interface>>
    }
    class PreventsLedgerDeletion {
        <<trait>>
        +bootPreventsLedgerDeletion()
    }
    class SafeDeletionService {
        +check(Model, ?User) DeletionCheckResult
        +delete(Model, ?User) void
        +deactivate(Model, ?User) void
        +activate(Model, ?User) void
        +assertStoreIsActive(int) void
        +assertCanDeactivateStore(Store, ?User) void
        +assertCanDeactivateUser(User, ?User) void
        +assertCanChangeUserRole(User, string, ?User) void
    }

    Brand ..|> CompanyWideSharedEntity
    Customer ..|> CompanyWideSharedEntity
    Vendor ..|> CompanyWideSharedEntity
    Brand ..> ProtectsSharedEntityActiveStatus : uses
    Customer ..> ProtectsSharedEntityActiveStatus : uses
    Vendor ..> ProtectsSharedEntityActiveStatus : uses

    SaleInvoice ..|> FinalizableDocument
    SaleReturnInvoice ..|> FinalizableDocument
    PurchaseInvoice ..|> FinalizableDocument
    PurchaseReturn ..|> FinalizableDocument
    SaleInvoice ..> ProtectsFinalizedDocument : uses
    SaleReturnInvoice ..> ProtectsFinalizedDocument : uses
    PurchaseInvoice ..> ProtectsFinalizedDocument : uses
    PurchaseReturn ..> ProtectsFinalizedDocument : uses

    SaleInvoiceItem ..|> FinalizableDocumentItem
    SaleReturnInvoiceItem ..|> FinalizableDocumentItem
    PurchaseInvoiceItem ..|> FinalizableDocumentItem
    PurchaseReturnItem ..|> FinalizableDocumentItem
    SaleInvoiceExtraItem ..|> FinalizableDocumentItem
    SaleReturnExtraItem ..|> FinalizableDocumentItem
    PurchaseInvoiceExtraItem ..|> FinalizableDocumentItem
    PurchaseReturnExtraItem ..|> FinalizableDocumentItem
    SaleInvoiceItem ..> ProtectsFinalizedDocumentItem : uses
    SaleReturnInvoiceItem ..> ProtectsFinalizedDocumentItem : uses
    PurchaseInvoiceItem ..> ProtectsFinalizedDocumentItem : uses
    PurchaseReturnItem ..> ProtectsFinalizedDocumentItem : uses
    SaleInvoiceExtraItem ..> ProtectsFinalizedDocumentItem : uses
    SaleReturnExtraItem ..> ProtectsFinalizedDocumentItem : uses
    PurchaseInvoiceExtraItem ..> ProtectsFinalizedDocumentItem : uses
    PurchaseReturnExtraItem ..> ProtectsFinalizedDocumentItem : uses

    InventoryMovement ..|> ImmutableLedgerRecord
    CashMovement ..|> ImmutableLedgerRecord
    CashShift ..|> ImmutableLedgerRecord
    InventoryMovement ..> PreventsLedgerDeletion : uses
    CashMovement ..> PreventsLedgerDeletion : uses
    CashShift ..> PreventsLedgerDeletion : uses

    SafeDeletionService --> CompanyWideSharedEntity : polymorphic check
    SafeDeletionService --> FinalizableDocument : polymorphic check
    SafeDeletionService --> FinalizableDocumentItem : polymorphic check
    SafeDeletionService --> ImmutableLedgerRecord : polymorphic check
```

### 1.3 Explicit Boundaries (Phase 1 vs. Phase 2 vs. Separate Plans)

| Area | Status | Where Tracked |
|---|---|---|
| Safe deletion, `ON DELETE RESTRICT` FKs, immutability contracts/traits, `DeletionException`, `SafeDeleteAction`/`SafeDeleteBulkAction`, Option A+ shared entities, `inventory_movements.company_id`, inactive-store finalization/login/session guards | **Implemented (Phase 1)** | This document |
| Dynamic `isEffectivelyActive()` & scopes, global `BelongsToStore` inactive-store write guard, `InventoryService` inactive-store guards, cross-store dropdown cascading (`category_id`, `parent_id`, `shipping_destination_id`, `uom_id`, plus `attribute_id` note), missing `TernaryFilter`s, `HasDisplayLabel` contract, `SafeDeletionService` Strategy Pattern split, reusable `SafeActiveToggleColumn` | **Deferred (Phase 2)** | `phase_2_active_lifecycle_plan.md` artifact (Workstreams 1–8) |
| Safely disabling user transfer between stores for MVP v1 (`Store A -> Store B`, `Store A -> null`, `AssociateAction` unassigned-only filter) | **Planned (Separate MVP Task)** | [implementation_plan_disable_user_transfer_mvp.md](file:///d:/Herd/markt_pos/.z/implementation_plan_disable_user_transfer_mvp.md) |
| Scoped Roles & Permissions (`company` vs `store` vs `both`) | **Planned (Separate Enhancement)** | [Scoped Roles & Permissions enhancement.md](file:///d:/Herd/markt_pos/.z/Scoped%20Roles%20%26%20Permissions%20enhancement.md) |

---

## 2. Database Integrity Layer (3 Migrations)

All three Phase 1 migrations are applied cleanly on the local database and have fully reversible `down()` methods.

### 2.1 `2026_12_31_002524_harden_foreign_keys_for_safe_deletion.php`
Upgrades **26 high-risk foreign keys** from `CASCADE` or `SET NULL` to `ON DELETE RESTRICT`:

| Parent Table | Child Table & Column(s) | Previous Rule | New Rule | Rationale |
|---|---|---|---|---|
| `stores` | `users.store_id` | `SET NULL` | **`RESTRICT`** | Prevents silent privilege escalation to Company-Level (`isCompanyLevel()`). |
| `stores` | `products.store_id`, `product_variants.store_id`, `product_barcodes.store_id` | `CASCADE` | **`RESTRICT`** | Prevents wiping branch catalog/stock. |
| `stores` | `sale_invoices.store_id`, `sale_return_invoices.store_id`, `purchase_invoices.store_id`, `purchase_returns.store_id` | `CASCADE` | **`RESTRICT`** | Protects branch financial documents. |
| `stores` | `cash_shifts.store_id`, `cash_movements.store_id`, `inventory_movements.store_id` | `CASCADE` | **`RESTRICT`** | Protects cash and stock ledgers. |
| `product_variants` | `inventory_movements.variant_id` | `CASCADE` | **`RESTRICT`** | Protects stock movement ledger. |
| `customers` | `sale_invoices.customer_id`, `sale_return_invoices.customer_id` | `SET NULL` | **`RESTRICT`** | Preserves customer sales/return history (nullable still allows Walk-in sales). |
| `vendors` | `purchase_invoices.vendor_id`, `purchase_returns.vendor_id` | `SET NULL` | **`RESTRICT`** | Preserves supplier purchase/return history. |
| `users` | `sale_invoices` (`created_by`, `finalized_by`), `sale_return_invoices` (`created_by`, `finalized_by`), `purchase_invoices` (`created_by`, `finalized_by`), `purchase_returns` (`created_by`, `finalized_by`), `inventory_movements.user_id`, `cash_shifts.closed_by` | `SET NULL` | **`RESTRICT`** | Preserves staff audit attribution. |

- **Intentionally preserved `CASCADE`:** Strictly owned sub-parts and auto-seeded store-only setup tables (`units_of_measure`, `attributes`, `product_categories`, `shipping_destinations`, `invoice_extra_item_presets`) so a genuinely empty newly created store can still be deleted cleanly.
- **Intentionally preserved `SET NULL`:** `products.tax_class_id` (required by [TaxFreezeTest.php](file:///d:/Herd/markt_pos/tests/Feature/TaxFreezeTest.php)), `products.category_id`, `products.brand_id`, `product_categories.parent_id`, `sale_invoices.shipping_destination_id`, and `companies.plan_id`.

### 2.2 `2026_12_31_002524_drop_unused_deleted_at_columns_from_products_and_variants.php`
Safely checks `Schema::hasColumn()` before dropping unused `deleted_at` columns from `products` and `product_variants` (neither model uses `SoftDeletes`). Reversible `down()` restores them.

### 2.3 `2026_12_31_115951_add_company_id_to_inventory_movements_table.php`
Closes a **live multi-tenant leak** discovered during review (`SD-11`): `InventoryMovement` previously used `BelongsToStore` **without** `BelongsToCompany`, meaning Company-Level users (who skip `BelongsToStore`) saw stock movements from **all companies** on `InventoryMovementResource`.
- Adds nullable `company_id` after `id`.
- Backfills `inventory_movements.company_id` from `stores.company_id` via `JOIN`.
- Changes `company_id` to `NOT NULL`, adds FK `companies.id` (`CASCADE`), and adds composite indexes:
  - `inventory_movements_company_created_idx` on `['company_id', 'created_at']`
  - `inventory_movements_company_store_created_idx` on `['company_id', 'store_id', 'created_at']`
- Reversible `down()` drops both indexes, FK, and column.
- Paired with `BelongsToCompany` + `'company_id'` fillable on [InventoryMovement.php](file:///d:/Herd/markt_pos/app/Models/InventoryMovement.php) and `'company_id' => $lockedVariant->company_id ?? $lockedVariant->product->company_id` inside `InventoryService::recordMovement()` (safe even without an authenticated session).

---

## 3. Domain Contracts, Auto-Booted Model Traits & Exceptions

### 3.1 Polymorphic Contracts & Auto-Booted Traits (18 Models)

| Contract (`app/Contracts/`) | Auto-Booted Trait (`app/Models/Concerns/`) | Models Using It | Exact Behavior |
|---|---|---|---|
| `CompanyWideSharedEntity` (marker interface) | `ProtectsSharedEntityActiveStatus` | `Brand`, `Customer`, `Vendor` | On `creating`, forces `is_active = true` when `Auth::user()` is store-level. On `updating`, reverts any dirty `is_active` change back to `getOriginal('is_active')` when `Auth::user()` is store-level (allowing typo/phone edits while locking active status across Filament, POS RPCs, and direct Eloquent writes). All 3 models also document `protected $attributes = ['is_active' => true]` with a clear PHPDoc note. |
| `FinalizableDocument` (`isDraft()`, `isFinalized()`) | `ProtectsFinalizedDocument` | `SaleInvoice`, `SaleReturnInvoice`, `PurchaseInvoice`, `PurchaseReturn` | Blocks Eloquent `deleting` with `DeletionException::cannotDeleteFinalizedDocument()` whenever `$model->isFinalized()`. |
| `FinalizableDocumentItem` (`parentDocument(): BelongsTo`) | `ProtectsFinalizedDocumentItem` | `SaleInvoiceItem`, `SaleReturnInvoiceItem`, `PurchaseInvoiceItem`, `PurchaseReturnItem`, `SaleInvoiceExtraItem`, `SaleReturnExtraItem`, `PurchaseInvoiceExtraItem`, `PurchaseReturnExtraItem` | Queries `$item->parentDocument()->first()` with **normal global scopes active (fail-closed, `SD-10`)**: throws `DeletionException::unauthorizedManagement()` if `! $parent`, and `DeletionException::cannotDeleteFinalizedDocument()` if `$parent->isFinalized()`. |
| `ImmutableLedgerRecord` (marker interface) | `PreventsLedgerDeletion` | `InventoryMovement`, `CashMovement`, `CashShift` | Unconditionally throws `DeletionException::immutableLedgerRecord()` inside `static::deleting`. (`CashShift` keeps its own `saving` hook untouched.) |

### 3.2 `App\Exceptions\DeletionException`
Extends `BusinessLogicException` (therefore `dontReport` and rendered as HTTP `422` JSON via `RpcResponse` in JSON requests). Static factories:
- `blockedByDependencies(DeletionCheckResult $result): self`
- `blockedGeneric(bool $canDeactivate = false): self`
- `cannotDeleteFinalizedDocument(): self`
- `immutableLedgerRecord(): self`
- `cannotDeactivateWithOpenShift(int $openShiftsCount): self`
- `cannotDeactivateLastCompanyAdmin(): self`
- `cannotDeleteLastCompanyAdmin(): self`
- `cannotDeactivateSelf(): self`
- `cannotDeleteSelf(): self`
- `unauthorizedManagement(): self`
- `cannotDeleteStandardRole(): self`
- `inactiveStoreOperationNotAllowed(): self`

### 3.3 `App\Support\Deletion\DeletionCheckResult`
Immutable `readonly` DTO with a **private constructor** (`SD-14`):
- `DeletionCheckResult::allowed(string $entityType, bool $canDeactivate = false): self`
- `DeletionCheckResult::blocked(string $entityType, array $blockers, bool $canDeactivate = false): self` — filters counts `> 0` and throws `InvalidArgumentException` if empty.
- `DeletionCheckResult::fromDependencyCounts(string $entityType, array $dependencyCounts, bool $canDeactivate = false): self` — filters positive counts and delegates to `allowed()` or `blocked()`.
- `hasBlocker(string $key): bool`
- `formattedBlockersMessage(): string` — formats localized blocker labels using `lang/{locale}/deletion.php` and appends `deletion.deactivate_instead_hint` **only when `$this->canDeactivate === true`**.

#### `canDeactivate` 3-Rule Decision Matrix (`SD-15`)
`canDeactivate` answers one UX question: *"Since delete is blocked, should we suggest deactivating instead?"* It is `true` **only when all 3 conditions hold**:
1. The entity has an `is_active` column (`false` for `Role`, `Attribute`, `UnitOfMeasure`, documents, items, ledgers).
2. The record is currently active (`(bool) $record->is_active`).
3. Deactivation is allowed for this block reason (`false` for `unauthorized`, `self_account`, and `last_company_admin`).

---

## 4. `SafeDeletionService` Architecture, Scoping & Concurrency Rules

[SafeDeletionService.php](file:///d:/Herd/markt_pos/app/Services/SafeDeletionService.php) is strictly **stateless and Laravel Octane-safe** (no mutable static state; resolved via `make()` → `app(static::class)`).

### 4.1 Explicit Actor Tenant & Store Scope Guard (`isRecordOutsideActorScope`)
Runs **before** `check()`, `delete()`, `deactivate()`, `activate()`, `assertCanDeactivateStore()`, and `assertCanDeactivateUser()` so cross-tenant and cross-store calls are rejected cleanly even in unauthenticated/CLI/queue contexts (`SD-13`):
- Skips when `$actor === null || $actor->isSuperAdmin()`.
- For `FinalizableDocumentItem`: loads `$record->parentDocument()->first()` with **normal global scopes active** and fails closed (`! ($parent instanceof Model) || $this->isRecordOutsideActorScope($parent, $actor)`).
- Checks `company_id` match when `array_key_exists('company_id', $attributes)` (including rejecting `null`).
- For store-level actors, checks `store_id` match when `array_key_exists('store_id', $attributes)`.
- In `deactivate()` and `activate()`, the **pre-transaction** guard is kept (fast-fail + throws `unauthorizedManagement()` instead of silent `null` return); the redundant post-lock duplicate check was removed (`SD-13`).

### 4.2 Per-Entity Pre-Delete Dependency Matrix

| Entity | Blocking Conditions | `canDeactivate` |
|---|---|---|
| **`Store`** | Any `users`, `products`, `product_variants`, `product_barcodes`, `sale_invoices`, `sale_return_invoices`, `purchase_invoices`, `purchase_returns`, `cash_shifts`, `cash_movements`, or `inventory_movements` | `(bool) $store->is_active` |
| **`User`** | Self-account, `! $user->isManageableBy($actor)`, last active `company_admin`, or any `cash_shifts` (`user_id`/`closed_by`), `cash_movements`, `inventory_movements`, `sale_invoices`, `sale_return_invoices`, `purchase_invoices`, `purchase_returns` (`created_by`/`finalized_by`) | `false` on auth/self/last-admin; else `(bool) $user->is_active` |
| **`Product`** | Any variant with `quantity != 0`, or referenced by any of the 4 invoice/return item tables or `inventory_movements` | `(bool) $product->is_active` |
| **`ProductVariant`** | `round($variant->quantity, 3) != 0.0`, or referenced by any of the 4 invoice/return item tables or `inventory_movements` | `(bool) $variant->is_active` |
| **`UnitOfMeasure`** | Any `product_variants.uom_id` | `false` |
| **`Customer`** | Store-level actor (`unauthorized`), or any `sale_invoices` / `sale_return_invoices` | `(bool) $customer->is_active` |
| **`Vendor`** | Store-level actor (`unauthorized`), or any `purchase_invoices` / `purchase_returns` | `(bool) $vendor->is_active` |
| **`ProductCategory`** | Any `products.category_id` or child `product_categories.parent_id` | `(bool) $category->is_active` |
| **`Brand`** | Store-level actor (`unauthorized`), or any `products.brand_id` | `(bool) $brand->is_active` |
| **`Attribute`** | Any pivot rows in `variant_attribute_value` joined to `attribute_values` *(counts total variant links in 1 fast 2-table join without touching `product_variants`'s store scope; avoids `whereHas` miscounting values instead of links)* | `false` |
| **`ShippingDestination`** | Any `sale_invoices.shipping_destination_id` | `(bool) $destination->is_active` |
| **`Role`** | Standard role (`is_standard_role($role->name)`), or any rows in `model_has_roles` (scoped by `company_id` team key) | `false` |
| **`FinalizableDocument`** | `! $document->isDraft()` (`finalized_document`) | `false` |
| **`FinalizableDocumentItem`** | Parent missing/hidden by global scopes (`unauthorized`), or parent `isFinalized()` (`finalized_document`) | `false` |
| **`ImmutableLedgerRecord`** | Always blocked (`immutable_ledger`) | `false` |
| **`InvoiceExtraItemPreset`** | None (snapshotted on invoices) | `(bool) $record->is_active` |

### 4.3 Exact Audit of Remaining `withoutGlobalScope('store')` Calls (`SD-12`)
All **12 non-mandatory** `withoutGlobalScope('store')` / `withoutGlobalScopes()` calls were removed. Only **two intentional categories** remain in [SafeDeletionService.php](file:///d:/Herd/markt_pos/app/Services/SafeDeletionService.php):

1. **User cross-store history & open shifts (lines `436–460`, `706`):**
   - `checkUser()`: `CashShift`, `CashMovement`, `InventoryMovement`, `SaleInvoice`, `SaleReturnInvoice`, `PurchaseInvoice`, `PurchaseReturn`.
   - `assertCanDeactivateUserLocked()`: `CashShift`.
   - *Why:* Protects against missing historical records or open shifts from a sibling store when a user previously worked in Store B before moving to Store A (or was Company-Level before assignment). `BelongsToCompany` remains active at the SQL level (including on `InventoryMovement` since `SD-11`).
2. **Temporary Phase 1 cross-store dropdown entities (lines `511`, `542–543`, `574`):**
   - `checkUnitOfMeasure()` (`ProductVariant`), `checkProductCategory()` (`Product`, child `ProductCategory`), `checkShippingDestination()` (`SaleInvoice`).
   - *Why:* Until Phase 2 locks down cross-store dropdowns in `ProductForm`, `ProductCategoryForm`, `SaleInvoiceForm`, and `VariantsRelationManager` (`attribute_id` too!), a Company Admin can attach a Store A record to a Store B row. Tracked for cleanup in Phase 2 once dropdowns are store-scoped.

### 4.4 Pure Eloquent Company Admin Helpers (`SD-16`)
`isCompanyAdminUser()`, `lockCompanyAdminUsers()`, and `countActiveCompanyAdmins()` use **pure Eloquent** (`$user->roles()->where('name', Roles::COMPANY_ADMIN->value)->exists()` and `User::query()->where('company_id', ...)->whereHas('roles', ...)`):
- **Why not raw `DB::table()` joins?** Verified across the entire app that Spatie team ID (`setPermissionsTeamId($company->id)`) is consistently enforced by:
  - `CompanyPanelProvider` → `ApplyTenantScopes` (HTTP `/app` requests)
  - `AppServiceProvider` → `Livewire::addPersistentMiddleware([ApplyTenantScopes::class, ...])` (every Livewire action/modal)
  - `routes/web.php` → `/print/invoice/{type}/{id}` (`ApplyTenantScopes`)
  - Spatie's `PermissionServiceProvider` → automatic `OperationTerminated` listener clearing team ID under Octane
  - Zero background jobs/commands check roles today (and `RolesAndPermissionsSeeder` already saves/restores team ID in `try/finally`).
- **Why not `$user->isCompanyAdmin()` (`hasRole()`)?** Spatie's `hasRole()` calls `$this->loadMissing('roles')`, which reads a **stale in-memory collection** if `$user->roles` was loaded earlier in the request. Calling `$user->roles()->where(...)->exists()` always hits the database fresh inside deletion/deactivation/role-change guards (verified by `test_last_company_admin_protection_reads_fresh_database_roles_even_when_relation_cache_is_stale()`).

### 4.5 Locking, Concurrency & Pre-Delete Cleanup (`SD-17`)
- **`*Locked` Naming Contract:** Private methods suffixed with `Locked` (`assertCanDeactivateUserLocked`, `assertCanDeactivateStoreLocked`) require the caller to already hold a `lockForUpdate()` row lock inside a DB transaction. Both public methods — `assertCanDeactivateStore()` and `assertCanDeactivateUser()` — check actor scope and acquire `lockForUpdate()` first before delegating.
- **`assertStoreIsActive(int $storeId)` (`SD-5`):** Checks `Store::query()->whereKey($storeId)->where('is_active', true)->sharedLock()->exists()` so concurrent store deactivation and invoice finalization serialize cleanly.
- **`delete()`:** Locks target row (`lockRecordForMutation`), locks child `ProductVariant` rows (for `Product`), locks all company admin `User` rows in ascending `id` order (for deleting a `company_admin`), re-runs `check()`, performs pre-delete cleanup, calls `$locked->delete()`, and catches MySQL `SQLSTATE 23000 / errno 1451` as a rare race fallback.
- **Pre-delete cleanup:**
  - **`Store` (empty):** Deletes child `ProductCategory` models via Eloquent (`->get()->each->delete()`) so Spatie Media `'image'` files are purged cleanly instead of orphaned by SQL `CASCADE`.
  - **`User`:** Revokes DB `sessions`, deletes polymorphic `notifications`, and removes `model_has_roles` / `model_has_permissions` rows.

---

## 5. Access Control, Session Revocation, Observers & Storage Cleanup

- **[User.php](file:///d:/Herd/markt_pos/app/Models/User.php):** `canAccessPanel()` returns `false` when `! $this->is_active`, `! $this->company?->isActive()`, or `$this->isStoreLevel() && ! $this->store?->is_active`.
- **[ApplyTenantScopes.php](file:///d:/Herd/markt_pos/app/Http/Middleware/ApplyTenantScopes.php):** Logs out, invalidates session, regenerates CSRF token, and redirects to login with localized messages (`deletion.account_deactivated` / `deletion.store_deactivated`) across panel requests, persistent Livewire AJAX updates, and `/print/invoice/*`.
- **[SaleInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php) & [PurchaseInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/PurchaseInvoiceService.php):** Both `finalize()` and `finalizeReturn()` call `SafeDeletionService::make()->assertStoreIsActive((int) $document->store_id)`.
- **[HeaderCashShiftSwitcher.php](file:///d:/Herd/markt_pos/app/Livewire/HeaderCashShiftSwitcher.php):** Uses `Store::query()->active()->whereKey($storeId)->exists()` when opening shifts.
- **[ProductVariantObserver.php](file:///d:/Herd/markt_pos/app/Observers/ProductVariantObserver.php):** Skips low-stock alerts when variant, product, or store is inactive (still resets `low_stock_alert_fired` when stock replenishes), and filters recipients by `where('is_active', true)`.
- **[StorageCleanupServiceProvider.php](file:///d:/Herd/markt_pos/app/Providers/StorageCleanupServiceProvider.php):** Listens on `eloquent.deleted: *` (not `deleting`) so halted/rolled-back deletes never lose files, and cleans all Spatie media collections on `forceDeleted` using `$model->media()->get()->each->delete()` (`SD-3`).
- **[BelongsToStore.php](file:///d:/Herd/markt_pos/app/Models/Concerns/BelongsToStore.php):** `creating` hook only auto-fills `store_id` when `$modelCompanyId === null || (int) $modelCompanyId === (int) $user->company_id`, preventing cross-company `store_id` leakage if a store-level user ever creates a record for another company (`SD-19`).

---

## 6. Filament UI Actions, Resource Hardening & Translations

### 6.1 Reusable Actions
- **[SafeDeleteAction.php](file:///d:/Herd/markt_pos/app/Filament/Actions/SafeDeleteAction.php):** Extends `DeleteAction`, delegates to `SafeDeletionService::make()->delete($record, $actor)`, catches `DeletionException`, sends danger notification, and throws `(new Halt)->rollBackDatabaseTransaction(true)`.
- **[SafeDeleteBulkAction.php](file:///d:/Herd/markt_pos/app/Filament/Actions/SafeDeleteBulkAction.php):** Extends `DeleteBulkAction`, deletes safe authorized records while catching `DeletionException` per record, and formats clean outcomes in `notifyOutcome()` (`bulk_partial_*`, `bulk_none_deleted_*`, or default success).

### 6.2 Resource & Table Changes Summary

| Area | Key Changes |
|---|---|
| **Stores** (`StoresTable`, `EditStore`, `StoreResource`, `StoreSchema`, `StoreSettingsPage`) | `SafeDeleteAction` + guarded `toggleActive` (`SafeDeletionService::deactivate/activate`); `EditStore` `beforeSave`/`afterSave` open-shift & session revocation guards; `StoreSchema` hides `is_active` for store-level users and `StoreSettingsPage::save()` strips it server-side (`SD-8`); dead `SoftDeletingScope` removed from `StoreResource`; `TernaryFilter::make('is_active')` added. |
| **Store Users RM** (`UsersRelationManager`) | Removed `DissociateAction` & `DissociateBulkAction` (`SD-7`); swapped `DeleteBulkAction` → `SafeDeleteBulkAction`; restricted `AssociateAction` query to manageable users *(further hardening to unassigned-only tracked in [implementation_plan_disable_user_transfer_mvp.md](file:///d:/Herd/markt_pos/.z/implementation_plan_disable_user_transfer_mvp.md))*. |
| **Users** (`UsersTable`, `EditUser`) | Swapped delete actions to `SafeDeleteAction` / `SafeDeleteBulkAction`; hardened `toggleActive`, bulk `activate`, and bulk `deactivate` (`update_user` + `isManageableBy()` + `SafeDeletionService`); `EditUser` guards deactivation and last-admin role demotion. |
| **Products & Variants** (`ProductsTable`, `EditProduct`, `ProductForm`, `VariantsRelationManager`) | Swapped delete actions to `SafeDeleteAction` / `SafeDeleteBulkAction`; fixed `VariantsRelationManager` authorization bypass (`delete_product` / `delete_any_product`); added `Toggle::make('is_active')` to `ProductForm`. |
| **Shared Entities** (`BrandResource`, `CustomerResource`, `VendorResource`, `CustomersTable`, `VendorsTable`, `VendorForm`, `CustomerForm`, `config/company_standard_roles.php`) | Option A+ (`SD-6`): `canDelete` / `canDeleteAny` and `is_active` form toggles / `BrandResource` `ToggleColumn` locked to `isCompanyLevel()`; explicit `canViewAny`/`canView`/`canCreate`/`canEdit` added to `CustomerResource`; removed `delete_{brand,vendor,customer}` and `delete_any_*` from `Store Manager` in `company_standard_roles.php`; all 6 duplicated Filament create/edit `is_active` hooks replaced by `ProtectsSharedEntityActiveStatus`. |
| **Catalog & Roles** (`UnitOfMeasuresTable`, `EditUnitOfMeasure`, `ProductCategoriesTable`, `EditProductCategory`, `AttributeResource`, `AttributesTable`, `EditAttribute`, `ShippingDestinationResource`, `RolesTable`, `EditRole`) | Replaced all delete actions with `SafeDeleteAction` / `SafeDeleteBulkAction`; added missing single-row `SafeDeleteAction` to `ProductCategoriesTable`; grouped record actions inside `ActionGroup` with `recordActionsColumnLabel(__('app.actions'))`. |
| **Invoices & Returns** (`SaleInvoicesTable`, `ViewSaleInvoice`, `PurchaseInvoicesTable`, `ViewPurchaseInvoice`, `SaleReturnInvoicesTable`, `EditSaleReturnInvoice`, `ViewSaleReturnInvoice`, `PurchaseReturnsTable`, `ViewPurchaseReturn`) | Replaced `DeleteAction` with `SafeDeleteAction`; added `->visible(fn (SaleReturnInvoice $record): bool => $record->isDraft())` on `EditSaleReturnInvoice`; removed `DeleteBulkAction` from `SaleReturnInvoicesTable`. |
| **Inactive Store Form Polish** (`InvoiceExtraItemPresetForm`, `ProductCategoryForm`, `AttributeResource`, `ShippingDestinationResource`) | Applied `$query->active($record?->store_id)` to `store_id` form selects; removed `->active()` from `ShippingDestinationResource` table filter so historical records remain filterable. |

### 6.3 Resource-Isolated Translations
All deletion/deactivation strings live strictly in `lang/en/deletion.php` and `lang/ar/deletion.php` (never dumped into `app.php`), alongside field helper keys in `lang/{en,ar}/{brand,customer,store_settings}.php`.

---

## 7. Complete Application File Map & Verified PHPUnit Test Coverage

### 7.1 Key New & Modified Files (Matches Current `git status`)
- **Contracts (`app/Contracts/`):** `CompanyWideSharedEntity.php`, `FinalizableDocumentItem.php`, `ImmutableLedgerRecord.php` (+ existing `FinalizableDocument.php`).
- **Model Concerns (`app/Models/Concerns/`):** `PreventsLedgerDeletion.php`, `ProtectsFinalizedDocument.php`, `ProtectsFinalizedDocumentItem.php`, `ProtectsSharedEntityActiveStatus.php`, `BelongsToStore.php`.
- **Core Domain:** `app/Services/SafeDeletionService.php`, `app/Exceptions/DeletionException.php`, `app/Support/Deletion/DeletionCheckResult.php`.
- **Middleware / Observers / Providers / Services / Livewire:** `ApplyTenantScopes.php`, `ProductVariantObserver.php`, `StorageCleanupServiceProvider.php`, `InventoryService.php`, `SaleInvoiceService.php`, `PurchaseInvoiceService.php`, `HeaderCashShiftSwitcher.php`.
- **Filament Actions:** `SafeDeleteAction.php`, `SafeDeleteBulkAction.php`.
- **Migrations (`database/migrations/`):**
  - `2026_12_31_002524_harden_foreign_keys_for_safe_deletion.php`
  - `2026_12_31_002524_drop_unused_deleted_at_columns_from_products_and_variants.php`
  - `2026_12_31_115951_add_company_id_to_inventory_movements_table.php`
- **Factories (`database/factories/`):** `CompanyFactory.php`, `CustomerFactory.php`, `StoreFactory.php`, `UserFactory.php` (`e164PhoneNumber()` fix, `SD-20`).
- **Config & Translations:** `config/company_standard_roles.php`, `lang/{en,ar}/deletion.php`, `lang/{en,ar}/{brand,customer,store_settings}.php`.
- **Models (19 touched):** `Brand`, `Customer`, `Vendor`, `User`, `Plan`, `InventoryMovement`, `CashMovement`, `CashShift`, `SaleInvoice`, `SaleReturnInvoice`, `PurchaseInvoice`, `PurchaseReturn`, `SaleInvoiceItem`, `SaleReturnInvoiceItem`, `PurchaseInvoiceItem`, `PurchaseReturnItem`, `SaleInvoiceExtraItem`, `SaleReturnExtraItem`, `PurchaseInvoiceExtraItem`, `PurchaseReturnExtraItem`.

### 7.2 Test Suites

| Test Suite | Key Coverage |
|---|---|
| `tests/Unit/DeletionCheckResultTest.php` | Private factory contracts, strict `blocked()` empty-array exception, `fromDependencyCounts()` delegation, `canDeactivate` hint formatting |
| `tests/Feature/Deletion/SafeDeletionServiceTest.php` | All entities happy path + blockers, empty auto-seeded store delete + media cleanup, Spatie media survival on blocked deletes, cross-store & cross-company `isRecordOutsideActorScope` (with & without session, incl. `assertCanDeactivateUser`), fail-closed `FinalizableDocumentItem` guards, direct MySQL `errno 1451` `RESTRICT` checks, idempotent double-delete |
| `tests/Feature/Deletion/DeactivationAndAccessControlTest.php` | User/Store deactivation open-shift/self/last-admin guards, DB session revocation, `ApplyTenantScopes` + `canAccessPanel`, `assertStoreIsActive()` (active/inactive/missing), `StoreSettingsPage` `is_active` protection, low-stock observer inactive skipping, stale in-memory `$user->roles` cache test, multi-company Spatie team isolation (`SafeDeletionService`, `ListStores`, HTTP middleware), `ProtectsSharedEntityActiveStatus` across `Brand`/`Customer`/`Vendor` (store-level, company-level, CLI) |
| `tests/Feature/Deletion/DocumentImmutabilityTest.php` | All 4 documents, all 4 line-item models, all 4 extra-item models, all 3 immutable ledger models (including `CashShift` update allowed while delete blocked), contract assertions, draft deletion happy paths |
| `tests/Feature/Deletion/FilamentSafeDeleteActionsTest.php` | `SafeDeleteAction` rollback/media safety, `SafeDeleteBulkAction` partial delete summaries (EN/AR), `UsersRelationManager` no-dissociate, `VariantsRelationManager` `delete_product` auth, `UsersTable` toggle/bulk guards, `EditSaleReturnInvoice` draft visibility, Option A+ `Brand`/`Vendor`/`Customer` store-manager limits |
| `tests/Feature/InventoryServiceTest.php` | Includes `company_id` persistence without auth & multi-tenant/store isolation on `ManageInventoryMovements` |
| `tests/Feature/Filament/ToggleColumnAuthorizationTest.php` | Updated for Option A+ Company-Level `BrandResource` `is_active` toggle rules |
| `tests/Feature/Services/DomainExceptionContractsTest.php` | Missing-row fixture switched to `DB::table('sale_invoice_items')->whereKey(...)->delete()` so Eloquent immutability guard remains active |

---

## Part II — Historical Decision Log (`SD-1` to `SD-22`)

## 8. Historical Decision Log (`SD-1` to `SD-22`)

| ID | Topic & Context | Options Evaluated | Chosen Decision | Rejected Alternatives & Why |
|---|---|---|---|---|
| **SD-1** | **Hard Delete vs. Soft Deletes (`products` / `product_variants` had unused `deleted_at`)** | (1) Enable `SoftDeletes` globally; (2) Hard-delete unused records + block referenced records with **Deactivate (`is_active`)** alternative and drop unused `deleted_at`. | **Option 2:** Hard-delete only when unused; deactivate otherwise; drop unused `deleted_at` columns via reversible migration. | **Global `SoftDeletes`:** Complicates unique indexes (barcodes, emails, names), requires remembering `withTrashed()` on every historical invoice/report query, and duplicates the existing `is_active` lifecycle for MVP. |
| **SD-2** | **Database Foreign Key `ON DELETE` Rules** | (1) Rely on existing `CASCADE`/`SET NULL`; (2) Change *all* FKs to `RESTRICT` (breaking empty store delete & tax freeze); (3) Upgrade the 26 high-risk FKs to `RESTRICT` while preserving safe `CASCADE` (auto-seeded store setup tables / owned sub-parts) and `SET NULL` (`tax_class_id`, etc.). | **Option 3:** Surgical upgrade of 26 high-risk FKs to `ON DELETE RESTRICT` with reversible `down()`. | **Leaving `CASCADE`/`SET NULL`:** Silently wiped branch financial/stock ledgers, broke staff/partner attribution, and silently promoted store users to Company-Level (`users.store_id = NULL`). **Blanket `RESTRICT` everywhere:** Would break deleting empty auto-seeded stores and break `TaxFreezeTest` (`products.tax_class_id`). |
| **SD-3** | **Spatie Media Deletion Trap & `StorageCleanupServiceProvider`** | (1) Call `$record->delete()` and catch MySQL `errno 1451`; (2) Pre-validate dependencies in `SafeDeletionService::check()` *before* `$record->delete()`, switch attribute-file cleanup to `eloquent.deleted`, and purge all collections via `$model->media()->get()->each->delete()` on `forceDeleted`. | **Option 2:** Pre-check before `$record->delete()`, `eloquent.deleted` listener, and `media()->get()->each->delete()`. | **Catching `1451` after `$record->delete()`:** `InteractsWithMedia` deletes physical files in `static::deleting` *before* SQL runs — DB rollback leaves orphaned DB rows pointing to missing disk files. **`clearMediaCollection()` without args:** Only clears the `'default'` collection (missing `'avatar'`, `'image'`, `'images'`), whereas `media()->get()->each->delete()` purges every collection cleanly. |
| **SD-4** | **Store Deactivation Behavior (Child `is_active` Flags)** | (1) Loop and set `is_active = false` on all child products/customers/etc. when a store deactivates; (2) Only set `stores.is_active = false`, revoke store user sessions, and defer dynamic store-active inheritance (`isEffectivelyActive()`) to Phase 2. | **Option 2:** Do not mutate child `is_active` rows; defer effective-active inheritance to Phase 2. | **Cascading `is_active = false` onto child rows:** Loses which items were *individually* deactivated before the branch closed — re-activating the store later would either leave everything broken or accidentally re-enable discontinued products. |
| **SD-5** | **Back-Office Finalization on Inactive Stores** | (1) Rely only on store-level users being unable to log in; (2) Block `finalize()` and `finalizeReturn()` in `SaleInvoiceService` & `PurchaseInvoiceService` for inactive stores via shared `SafeDeletionService::assertStoreIsActive()` with `sharedLock()`. | **Option 2:** Shared `assertStoreIsActive(int $storeId)` helper using `sharedLock()`. | **Relying on login block alone:** Company-Level users can still log in and access inactive stores' back-office drafts, creating inconsistent behavior vs. POS and cash shifts. **Duplicating 4 inline queries:** Replaced with a single shared lock-aware helper. |
| **SD-6** | **Shared Entities (`Brand`, `Vendor`, `Customer`) Governance (Option A+)** | (1) Split `Brand`/`Vendor`/`Customer` per store (add `store_id`); (2) Keep company-wide with store-level delete allowed; (3) **Option A+:** Keep company-wide (no `store_id`), mark with `CompanyWideSharedEntity`, allow store staff to view/create/edit details, lock **both Delete & `is_active`** to Company-Level via UI + `SafeDeletionService` + `ProtectsSharedEntityActiveStatus`. | **Option 3 (Option A+)** + auto-booted `ProtectsSharedEntityActiveStatus` trait removing 6 duplicated Filament hooks. *(Note: Locking **all** editing to Company-Level was discussed and intentionally kept as Option A+ for now so branch staff can fix customer typos/phones.)* | **Splitting per store:** Major migration/duplication headache across POS, reports, and multi-branch suppliers/customers. **Allowing store staff to delete/deactivate shared records:** A single branch manager could hide or delete a brand/vendor/customer actively used by sibling branches. **6 copy-pasted Filament hooks:** Easily forgotten on POS quick-create or `createOptionForm` modals; model trait enforces it everywhere automatically. |
| **SD-7** | **Store `UsersRelationManager` Dissociate Actions** | (1) Keep `DissociateAction` / `DissociateBulkAction`; (2) Remove both actions. | **Option 2:** Removed both actions. | **Keeping Dissociate:** Sets `users.store_id = null`, which silently promotes a store-level employee to **Company-Level access** (`User::isCompanyLevel()`). |
| **SD-8** | **`is_active` Toggle on `StoreSettingsPage`** | (1) Leave visible in shared `StoreSchema`; (2) Show only to Company-Level users and strip server-side in `StoreSettingsPage::save()`. | **Option 2:** UI hidden + server-side strip. | **Leaving editable by store managers:** A store manager could accidentally deactivate their own store and immediately lock out the entire branch. |
| **SD-9** | **Immutability Contracts & Auto-Booted Traits (15 Models)** | (1) Repeat anonymous `static::deleting` closures in each model + `instanceof` lists in `SafeDeletionService`; (2) Extract `ImmutableLedgerRecord` + `PreventsLedgerDeletion`, `ProtectsFinalizedDocument`, and `FinalizableDocumentItem` + `ProtectsFinalizedDocumentItem` (covering all 4 documents, 4 line items, **4 extra items**, and 3 ledgers). | **Option 2:** Contracts + auto-booted traits + polymorphic dispatch in `SafeDeletionService`. | **Duplicated closures & hardcoded class lists:** Easy to miss models (the 4 `*ExtraItem` models were originally unprotected!) and cluttered `SafeDeletionService`. |
| **SD-10** | **Fail-Closed Parent Lookup on `FinalizableDocumentItem`** | (1) Keep `->parentDocument()->withoutGlobalScopes()->first()` (preventing fail-open on hidden parents); (2) Remove `withoutGlobalScopes()` and **fail closed** when `! $parent` (`unauthorized`). | **Option 2:** Normal global scopes + fail-closed (`! $parent` → `unauthorized`). | **Simple removal without fail-closed check:** If Store A hid a Store B finalized parent invoice, `$parent` would return `null` and fail *open* (allowing deletion!). **Keeping `withoutGlobalScopes()`:** Unnecessary bypass once `! $parent` fails closed. |
| **SD-11** | **Adding `company_id` & `BelongsToCompany` to `inventory_movements`** | (1) Keep `whereHas('store', ...)` workaround in `SafeDeletionService`; (2) Add `company_id` column, backfill from `stores`, add composite indexes, apply `BelongsToCompany` to `InventoryMovement`, and persist `company_id` in `InventoryService::recordMovement()`. | **Option 2:** Full multi-tenant column + global scope + composite indexes. | **Keeping `whereHas('store', ...)` workaround:** Left a **live multi-tenant leak** open — Company-Level users bypassed `BelongsToStore` on `InventoryMovementResource` and saw **all companies'** inventory movements. |
| **SD-12** | **Cleaning Up Non-Mandatory `withoutGlobalScope('store')` Calls** | (1) Keep defensive `withoutGlobalScope('store')` across `SafeDeletionService`; (2) Remove all 12 unnecessary calls, keeping only `User` cross-store history/open-shift checks and the 3 temporary Phase 1 cross-store dropdown checks (`UnitOfMeasure`, `ProductCategory`, `ShippingDestination`). | **Option 2:** Minimal required scope bypasses only, with Phase 2 cleanup note added. | **Unnecessary scope bypasses:** Obscured where real cross-store risk actually existed and fought the project's global-scope convention (`rules-4.md`). |
| **SD-13** | **Actor Scope Guard (`isRecordOutsideActorScope`) & Post-Lock Duplication** | (1) Rely solely on global scopes; (2) Add explicit `isRecordOutsideActorScope()` pre-check in `check()`, `delete()`, `deactivate()`, `activate()`, `assertCanDeactivateStore()`, `assertCanDeactivateUser()` — and remove redundant post-lock duplicate checks in `deactivate()` / `activate()`. | **Option 2:** Keep pre-transaction `isRecordOutsideActorScope()` (fast-fail + throws `unauthorizedManagement()` instead of silent `null`); remove redundant post-lock duplicates. | **Relying only on global scopes:** Unauthenticated CLI/queue/direct service calls bypass `auth()->hasUser()`, allowing cross-store/cross-tenant deletion if `$actor` is passed directly. **Duplicate post-lock checks:** `company_id` never changes, `User` already re-checks `isManageableBy()`, and SQL global scopes enforce tenant/store on HTTP lock queries. |
| **SD-14** | **`DeletionCheckResult` Factories & Strict Invariants** | (1) Public constructor + loose `blocked()`; (2) Private constructor, strict `blocked()` (throws `InvalidArgumentException` on empty blockers), and `fromDependencyCounts()` delegating to `allowed()` or `blocked()`. | **Option 2:** Explicit, impossible-to-misuse factory API + `DeletionCheckResultTest`. | **Loose `blocked()` allowing empty counts:** Silently creates nonsensical "blocked with 0 reasons" states. |
| **SD-15** | **`canDeactivate` Hint Decision Matrix** | (1) Hardcode `canDeactivate: true` for models with `is_active`; (2) Apply 3-rule matrix: has `is_active`, currently `is_active === true`, and deactivation is allowed for the blocker (`false` for `unauthorized`, `self_account`, `last_company_admin`). | **Option 2:** 3-rule dynamic matrix. | **Hardcoding `true`:** Confusingly tells users *"You can deactivate it instead"* when a record is already inactive, lacks `is_active`, or cannot be deactivated (`self`/`last_company_admin`/`unauthorized`). |
| **SD-16** | **Pure Eloquent Company Admin Helpers & Fresh DB Query** | (1) Raw `DB::table()` + manual Spatie config joins (avoiding unset team ID); (2) `$user->isCompanyAdmin()` (`hasRole()`); (3) Pure Eloquent `$user->roles()->where(...)->exists()` + `User::query()->whereHas('roles', ...)` (Option A) with PHPDoc warning. | **Option 3:** Pure Eloquent querying DB directly (consistent with `StoresTable`, `CreateUser`, `User::isManageableBy()`). | **Raw `DB::table()` joins:** Over-engineered for this app — verified `ApplyTenantScopes`, `Livewire::addPersistentMiddleware`, `/print/invoice/*`, and Spatie's Octane listener enforce team ID consistently. **`$user->isCompanyAdmin()`:** Calls `loadMissing('roles')`, which reads a **stale in-memory collection** inside transactional last-admin guards. |
| **SD-17** | **`*Locked` Naming Contract on `assertCanDeactivateUser()`** | (1) Leave `assertCanDeactivateUser()` delegating directly to `assertCanDeactivateUserLocked()` without locking the user row; (2) Mirror `assertCanDeactivateStore()`: check actor scope + acquire `lockForUpdate()` first. | **Option 2:** Consistent scope check + pessimistic user row lock. | **Skipping row lock:** Violated the `*Locked` precondition convention on calls from `EditUser::beforeSave()`. |
| **SD-18** | **`SafeDeleteBulkAction` Messaging & `HasDisplayLabel` Contract** | (1) Special-case `$skippedCount === 1` with `$lastException` branching & hardcoded label attribute guessing; (2) Simplify to uniform bulk outcome (`notifyOutcome()`), and defer clean `HasDisplayLabel` model contract to Phase 2 (Workstream 6). | **Option 2:** Readable `notifyOutcome()` now; `HasDisplayLabel` tracked in Phase 2. | **`$skippedCount === 1` special branch:** Confusing complexity when a single selected record already clearly identifies itself in a bulk summary. |
| **SD-19** | **`BelongsToStore::creating` Cross-Company `store_id` Guard** | (1) Unconditionally auto-fill `$model->store_id = $user->store_id`; (2) Only auto-fill when `$modelCompanyId === null || (int) $modelCompanyId === (int) $user->company_id`. | **Option 2:** Tenant-safe auto-fill guard. | **Unconditional auto-fill:** A store-level user creating a record for another company (e.g., Company B admin with `store_id = null`) would silently leak Company A's `store_id` onto Company B's record. |
| **SD-20** | **Factory Phone Numbers vs. Filament `->tel()` Regex** | (1) Keep `fake()->phoneNumber()`; (2) Switch `CompanyFactory`, `CustomerFactory`, `StoreFactory`, `UserFactory` to `fake()->e164PhoneNumber()`. | **Option 2:** `fake()->e164PhoneNumber()` across all 4 factories. | **`fake()->phoneNumber()`:** Randomly generates extensions like `x123` that fail Filament's `->tel()` regex, causing flaky CI failures (caught by `CustomerResourceTest::test_can_edit_customer`). |
| **SD-21** | **Phase 2 Scope Deferrals (`SafeActiveToggleColumn`, Strategy Pattern, Active Scoping)** | (1) Expand Phase 1 indefinitely; (2) Capture cleanly in `phase_2_active_lifecycle_plan.md` (Workstreams 1–8) including `SafeActiveToggleColumn` (Workstream 8) and `SafeDeletionService` Strategy decomposition (Workstream 7). | **Option 2:** Ship clean, verified Phase 1 and execute Phase 2 systematically. | **Scope creep in Phase 1:** Mixing broad active-scoping/UI rewrites with FK hardening and immutability guards delays review and increases regression risk. |
| **SD-22** | **Disabling Store User Transfers in MVP v1** | (1) Keep silent `AssociateAction` moving cashiers across branches (e.g., Nasr City → Maadi); (2) Build full transfer workflow now; (3) Disable transfers for MVP v1 (block `Store A -> Store B` & `Store A -> null`, filter `AssociateAction` to unassigned users only) and document full v2 spec in `Out of Scope for v1.md`. | **Option 3 (Planned separately):** Documented in full at [implementation_plan_disable_user_transfer_mvp.md](file:///d:/Herd/markt_pos/.z/implementation_plan_disable_user_transfer_mvp.md) and linked in [srs.md](file:///d:/Herd/markt_pos/.z/srs.md#L509). | **Silent `AssociateAction`:** Dangerous UX — moves active cashiers silently with forced logout and no open-shift guard. **Full transfer workflow in v1:** Needs audit logs, open-shift verification, role checks, and cross-store reporting handling better suited for v2.0+. |
