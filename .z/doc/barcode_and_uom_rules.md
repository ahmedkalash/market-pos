# Barcode Scanning & Unit of Measurement (UOM) — Complete Domain Rules, Architecture & Decision Log

> **Last Updated:** 2026-12-26
>
> **Purpose:** This document is the **single source of truth** for **Multi-Tenant Barcode Scanning** (POS Terminal + all Back-Office Invoice & Return forms), **Unit of Measurement (UOM) Decimal Support**, and the **POS Variant / Cart DTO Contract**. A developer reading only this document should understand every schema constraint, lookup rule, UI/scanner separation, UOM precision rule, concurrency guard, and why each architectural choice was made.
>
> **Authority:** Consolidated from the POS Barcode Implementation Plan and post-commit code review/remediation work (`P2.1`–`P2.3`, `F.1`, `F.2`, `F.4`, `F.5`), with every schema column, enum value, service signature, UI shortcut, and edge case verified against the **live implemented codebase**.
>
> **Related Documentation:**
> - [`sale_invoice_pos_rules.md`](./sale_invoice_pos_rules.md) — POS Terminal checkout, held carts, pricing, and Back-Office Sale Invoices.
> - [`sale_return_rules.md`](./sale_return_rules.md) — Back-Office Sale Return refund math & lifecycle.
> - [`out of scope for v1.md`](../out%20of%20scope%20for%20v1.md) — Deferred V2 features (camera scanning, weighted scale barcodes, Return-form `withSum()` N+1 optimization).
>
> **For Future Developers & Fresh AI Sessions:** Read **Section 8 (Historical Decision Log `BD-1`–`BD-15`)** before refactoring, auditing, or questioning these rules. Intentional decisions listed there are **not bugs** and must not be changed without explicit product-owner approval.

---

## Table of Contents

### Part I — Living Architecture & Business Rules
1. [Scope, Entry Points & V2 Deferrals](#1-scope-entry-points--v2-deferrals)
2. [Multi-Tenant Barcode Database Schema & Normalization](#2-multi-tenant-barcode-database-schema--normalization)
3. [Barcode Lookup Pipeline (`BarcodeLookupService`, Enum & DTOs)](#3-barcode-lookup-pipeline-barcodelookupservice-enum--dtos)
4. [POS Terminal Two-Input & Cart Architecture](#4-pos-terminal-two-input--cart-architecture)
5. [Back-Office Unified Scanner (`BarcodeScannerInput`) & Form Rules](#5-back-office-unified-scanner-barcodescannerinput--form-rules)
6. [Unit of Measurement (UOM) Decimal Support & Fractional Quantities](#6-unit-of-measurement-uom-decimal-support--fractional-quantities)
7. [QA Seeder Data, Application File Map & Test Suite Coverage](#7-qa-seeder-data-application-file-map--test-suite-coverage)

### Part II — Historical Decision Log (`BD-1` to `BD-15`)
8. [Historical Decision Log (Why Decisions Were Made & Alternatives Rejected)](#8-historical-decision-log-bd-1-to-bd-15)

---

## Part I — Living Architecture & Business Rules

## 1. Scope, Entry Points & V2 Deferrals

Barcode scanning and UOM quantity rules operate consistently across **5 entry points**:

| Entry Point | Channel | Barcode Behavior | Name Search Behavior | UOM Precision Rule |
| :--- | :--- | :--- | :--- | :--- |
| **`PosTerminal`** (`/app/pos`) | POS | `#barcodeInput` (`F2`) + global `Enter`-only HID wedge | `#searchInput` (`F3`, name-only catalog filter) | Editable fractional cart qty (`1`–`3` dp); blocks `0` or integer `< 1` stock |
| **`SaleInvoiceForm`** | Back-Office | `BarcodeScannerInput` (`requireStock: true, requireActive: true`) | `product_search` (`fullNameSearch`, `limit(30)`, eager-loads `barcodes`) | `UnitOfMeasureService` rule & `step` per variant |
| **`PurchaseInvoiceForm`** | Back-Office | `BarcodeScannerInput` (`requireStock: false, requireActive: true`) | `product_search` (`fullNameSearch`, `limit(30)`, eager-loads `barcodes`) | `UnitOfMeasureService` rule & `step` per variant |
| **`SaleReturnInvoiceForm`** | Back-Office | `BarcodeScannerInput` (`requireStock: false, requireActive: false`, matches `original_invoice_id`) | `product_search` (`options()` + `preload()` + name-only `getSearchResultsUsing()`) | `UnitOfMeasureService` rule & `step` per variant |
| **`PurchaseReturnForm`** | Back-Office | `BarcodeScannerInput` (`requireStock: false, requireActive: false`, matches `original_invoice_id`; `addOriginalItemToReturn()` enforces physical stock) | `product_search` (`options()` + `preload()` + name-only `getSearchResultsUsing()`) | `UnitOfMeasureService` rule & `step` per variant |

### Intentionally Out of Scope for V1 (Deferred to V2)
See [`out of scope for v1.md`](../out%20of%20scope%20for%20v1.md) for full specs:
- **Camera-based barcode scanning:** Future frontend camera modal can feed decoded strings straight into `PosTerminal`'s `enqueueBarcodeScan()` → `scanBarcode()` → `BarcodeLookupService::lookup()` pipeline with zero backend/DB changes.
- **Scale-generated weighted/price-embedded barcodes (`20`/`21` prefix stickers):** Deferred to V2 (`ScaleBarcodeParser`).
- **Return-form per-item `SUM(quantity)` `withSum()` N+1 optimization:** Current live `SUM` queries are retained in V1 for maximum financial accuracy and low day-to-day invoice line counts (`<= 50–100` lines); the full `Option C` `withFinalizedReturnedQuantity()` design is documented in `out of scope for v1.md`.

---

## 2. Multi-Tenant Barcode Database Schema & Normalization

### 2.1 `product_barcodes` Schema (`2026_04_26_130602` + `2026_12_25_003129`)

- Columns: `id`, `company_id` (`NOT NULL`, FK → `companies` cascade delete), `store_id` (`NOT NULL`, FK → `stores` cascade delete), `product_variant_id` (FK → `product_variants` cascade delete), `barcode` (`string(255)`).
- Indexes:
  - **`product_barcodes_company_store_barcode_unique`**: Composite `UNIQUE (company_id, store_id, barcode)` — allows multiple companies and multiple stores within the same company to sell the same manufacturer EAN-13/UPC while blocking duplicates inside the same store.
  - **`product_barcodes_store_barcode_index`**: Composite index `(store_id, barcode)` for fast store-scoped lookup.

### 2.2 Automatic Tenant Population & Write-Time Normalization (`ProductBarcode`)

In `app/Models/ProductBarcode.php`:
1. **Model traits:** Uses `BelongsToCompany` and `BelongsToStore`.
2. **`booted()` `creating` hook:** Resolves `company_id` and `store_id` directly from the parent `ProductVariant` (using `$barcode->productVariant` if loaded, else querying `ProductVariant` for `['id', 'company_id', 'store_id']`). This ensures company-level admins (`user->store_id = null`), factories, seeders, and tests never insert missing or wrong-store tenant IDs.
3. **`barcode()` Attribute mutator:** Automatically runs `BarcodeLookupService::make()->normalize($value)` on write so DB values always match runtime lookup normalization.

### 2.3 Back-Office Barcode Form Rules (`VariantsRelationManager.php`)

- Uses `->mutateStateForValidationUsing(...)` **and** `->dehydrateStateUsing(...)` calling `BarcodeLookupService::make()->normalize($state)` so Filament v4's validation rules (`unique`, in-form sibling duplicate check) run against the normalized ASCII barcode *before* DB persistence.
- `->unique(...)` scopes via `modifyRuleUsing` to both `company_id` and `store_id` of `$this->getOwnerRecord()`.
- Quantity helper closures strictly check `$operation === 'create'` vs. `$operation !== 'create'` (ensuring `View` mode shows accurate read-only lock wording rather than create wording).

---

## 3. Barcode Lookup Pipeline (`BarcodeLookupService`, Enum & DTOs)

### 3.1 Pure Domain Status Enum (`App\Enums\BarcodeScanStatus`)

Strictly **4 pure domain cases** (backed string values):

| Case | Value | Meaning |
| :--- | :--- | :--- |
| `Found` | `'found'` | Barcode matched in store and passed requested active/stock checks |
| `NotFound` | `'not_found'` | Normalized input is empty or no matching barcode exists in the store |
| `Inactive` | `'inactive'` | Variant or parent product is inactive (`! $variant->isFullyActive()`) when `$requireActive === true` |
| `OutOfStock` | `'out_of_stock'` | `(float) $variant->quantity <= 0` when `$requireStock === true` |

*(Authorization, missing `store_id`, and payload length errors are handled at the Livewire/Filament RPC boundary, never inside `BarcodeScanStatus`.)*

### 3.2 `BarcodeLookupService` (`app/Services/BarcodeLookupService.php`)

Stateless, Octane-safe domain service (`make()`):
1. **`normalize(string $rawBarcode): string`**
   - Strips ASCII control characters (`\x00-\x1F`, `\x7F`).
   - Converts Arabic-Indic (`٠-٩`) and Persian (`۰-۹`) numerals to ASCII `0-9` via `ARABIC_DIGIT_MAP`.
   - Trims leading/trailing whitespace.
2. **`lookup(string $rawBarcode, int $storeId, bool $requireStock = true, bool $requireActive = true): BarcodeLookupResultDTO`**
   - Short-circuits to `NotFound` (`0` DB queries) if normalized string is empty.
   - Queries `ProductBarcode::query()->filterByStore($storeId)->where('barcode', $normalized)` (with `BelongsToCompany`/`BelongsToStore` active — **never** `withoutGlobalScopes()`) and eager-loads `productVariant.product`, `productVariant.unitOfMeasure`, `productVariant.barcodes`.
   - Precedence order:
     1. `! $variant` → `NotFound`
     2. `$requireActive && ! $variant->isFullyActive()` → `Inactive`
     3. `$requireStock && (float) $variant->quantity <= 0` → `OutOfStock`
     4. Otherwise → `Found`

### 3.3 `BarcodeLookupResultDTO` & `PosProductVariantDTO`

- **`BarcodeLookupResultDTO` (`app/DTOs/BarcodeLookupResultDTO.php`):** `final readonly` result (`status`, `barcode`, `?ProductVariant $variant`, plus `isFound()`, `productName()`, `stock()`).
- **`PosProductVariantDTO` (`app/DTOs/Pos/PosProductVariantDTO.php`):** Canonical `final readonly` `Arrayable` presenter (19 fields including `allow_decimals`, `allowed_decimals`, and `is_active` via `$variant->isFullyActive()`).
  - **`toArray()`:** Emits `id` and `price` for POS catalog cards and barcode scan responses.
  - **`toCartItemArray(float $qty, string $priceType, string $discountType, float $discountAmount, bool $stockWarning): array`:** Maps `id` → `variant_id`, `price` → `retail_price` (omitting raw `id`/`price`), and merges the 5 draft-line fields (`qty`, `priceType`, `discountType`, `discountAmount`, `stock_warning`) for `PosCheckoutService::getDraftInvoiceForRehydration()`.

---

## 4. POS Terminal Two-Input & Cart Architecture

### 4.1 Dedicated Two-Input UI Split (`pos-terminal.blade.php`)

- **`#barcodeInput` (Shortcut `F2`) — Barcode-Only:**
  - Bound to Alpine `barcodeQuery` (never `$wire.search`), `dir="ltr"`.
  - Shows scanner readiness pill (`Scanner Ready` / `Scanning...`) + clear button + manual `Scan` trigger.
  - On `Enter` (with IME composition guard `e.isComposing || e.keyCode === 229`), synchronously normalizes and clears `barcodeQuery`, then pushes onto FIFO `scanQueue` → `PosTerminal::scanBarcode()`.
  - After scanning (or store switch / checkout / draft resume), focus returns cleanly to `#barcodeInput`.
- **`#searchInput` (Shortcut `F3`) — Name-Only Catalog Filter:**
  - Syncs to `$wire.search` with 500 ms debounce; clears cleanly via `Escape`, `×` Clear button, or `clear_search` / `show_all_products` buttons.
  - Queries product/variant names (`fullNameSearch`) without barcode-burst heuristics or catalog barcode fallbacks.
  - Active filter strip uses `dir="auto"` for mixed EN/AR text.

### 4.2 Global Background Wedge & Feedback UX

- **Global `keydown` listener:** Captures USB HID bursts outside editable inputs only when no modal is open and `storeId` is set (`<= 80ms` inter-key delta, `150ms` timeout reset, `>= 3` chars, terminated strictly by `Enter`; calls `e.preventDefault()` on `' '` when buffer is active).
- **Morph safety:** `wire:loading` and Alpine `x-show` are never placed on the same DOM element (`<span x-show="!isScanning">` wraps the Livewire loading icons).
- **Tiered `aria-live` banner + sounds:** Auto-dismisses at `5s` (success + `scan_add`), `8s` (warning + `warning`), `10s` (error + `error`), pausing on `@mouseenter` and resuming on `@mouseleave`.

### 4.3 Store Switching, Active Status & Asymmetric Checkout DTOs

- **Store switch (`PosTerminal::changeStore()`):** Updates session store ID and executes `$this->redirect(static::getUrl(), navigate: false)` (skipping redundant in-place context refresh; Blade ignores same-store clicks).
- **Inactive product lifecycle:**
  - Default catalog (`blank($this->search)`): hides inactive products/variants.
  - Active name search (`filled($this->search)`): surfaces matching inactive items dimmed with an **`Inactive`** badge (`is_active: false`); clicking them triggers warning feedback and blocks `addToCart()`.
  - Server-side `PosCheckoutService::saveDraftInvoice()` blocks checkout, holding, and finalizing held drafts containing inactive items (`! $variant->isFullyActive()`), and POS cart UI flags affected lines with an `Inactive` badge. *(Note: Back-Office `SaleInvoiceService::finalize()` was intentionally left untouched.)*
- **Asymmetric POS DTO boundaries:**
  - **Browser → Server (Checkout/Hold):** Alpine strips `this.cart` down to 5 trusted-input fields (`variant_id`, `qty`, `price_type`, `discount_type`, `discount_amount`), validated in `PosTerminal::validateCheckoutPayload()` and mapped into `App\DTOs\Checkout\CartItemDTO`. Prices, stock, and negotiability are always fetched authoritatively from MySQL under `lockForUpdate()`.
  - **Server → Browser (Catalog / Scan / Resume Draft):** Uses `PosProductVariantDTO::toArray()` (catalog/scan) and `PosProductVariantDTO::toCartItemArray()` (resumed drafts).

---

## 5. Back-Office Unified Scanner (`BarcodeScannerInput`) & Form Rules

### 5.1 `BarcodeScannerInput` (`app/Filament/Helpers/BarcodeScannerInput.php`)

Filament-native component extending `Filament\Forms\Components\TextInput`:
- Default field name `'barcode_scanner'` (`getDefaultName()`), `dehydrated(false)`, `columnSpan(1)`, `autofocus()`, `hiddenOn('view')`, `live(onBlur: true)`.
- `extraInputAttributes`: listens for `'x-on:focus-barcode.window'` and converts scanner trailing `Enter` into lookup via `'x-on:keydown.enter.prevent' => '$el.blur()'`.
- Uses global `lang/en|ar/app.php` scanner translations by default (`app.barcode_scanner`, `app.scan_barcode`, `app.barcode_scanner_helper`, `app.search`, `app.select_store_first`, `app.product_not_found`, `app.product_inactive`, `app.product_out_of_stock`, `app.item_added`), with fluent per-form overrides (`->helperText()`, `->missingStoreMessage()`, `->notFoundMessage()`, `->inactiveMessage()`, `->outOfStockMessage()`, `->storeField()`).
- Requires `->onFound(Closure $callback)` (throws `LogicException` if unset).

### 5.2 Back-Office Form Rules Matrix

1. **`SaleInvoiceForm`:** `BarcodeScannerInput::make()->requireStock()->requireActive()` (blocks zero-stock & inactive items on scan). `product_search` uses `->with(['product', 'barcodes'])->fullNameSearch($search)->limit(30)`.
2. **`PurchaseInvoiceForm`:** `BarcodeScannerInput::make()->requireStock(false)->requireActive()` (allows scanning zero-stock items for restocking, blocks inactive). `product_search` uses `->with(['product', 'barcodes'])->fullNameSearch($search)->limit(30)`.
3. **`SaleReturnInvoiceForm` & `PurchaseReturnForm`:**
   - 2-column items section (`BarcodeScannerInput` + `product_search`, `Repeater::make('items')->columnSpanFull()`).
   - `BarcodeScannerInput` uses `requireStock(false)->requireActive(false)` (only visible when `original_invoice_id` is filled and not `ViewRecord`).
   - `addScannedVariantToReturn()` matches scanned variant to unadded lines with remaining returnable qty on `original_invoice_id` (warns `product_not_in_invoice` if absent). In `PurchaseReturnForm`, `addOriginalItemToReturn()` enforces physical stock via `getRemainingReturnableQuantity()` (`no_remaining_quantity`).
   - `addOriginalItemToReturn()` on both return forms sends `Notification::make()->title(__('app.item_added'))->body($fullName)->success()->send()`.
   - `product_search` retains `->options(...)` + `->preload()` for immediate browsing of the invoice's items and defines `->getSearchResultsUsing(...)` with `->whereHas('variant', fn ($q) => $q->fullNameSearch($search))` so typing searches strictly **by name only** (and stays intentionally unlimited since it is scoped to one invoice).

---

## 6. Unit of Measurement (UOM) Decimal Support & Fractional Quantities

### 6.1 Schema, Defaults & Fail-Loudly Model Invariant

- **Migration (`2026_12_25_020443_add_decimal_support_to_units_of_measure_table.php`):** Adds `allow_decimals` (`boolean`, default `false`) and `allowed_decimals` (`unsignedTinyInteger`, default `0`) to `units_of_measure`, backfilling existing `Kilogram` & `Liter` (`3`) and `Meter` (`2`).
- **Default Catalog (`config/company_unit_of_measurements.php`, `DemoCompanySeeder`, `SeedDefaultStoreCatalogSettingsAction`):**
  - Decimal (`allow_decimals: true`): `Kilogram` (`3`), `Liter` (`3`), `Meter` (`2`).
  - Integer (`allow_decimals: false, allowed_decimals: 0`): `Piece`, `Gram`, `Milliliter`, `Box`, `Carton`, `Bag`, `Dozen`.
- **Model (`app/Models/UnitOfMeasure.php`):**
  - Constant `MAX_ALLOWED_DECIMALS = 3`.
  - **`booted()` `saving()` invariant guard:** When `! $uom->allow_decimals`, forces `allowed_decimals = 0`. When `$uom->allow_decimals`, requires `1 <= $decimals <= 3` and throws `\InvalidArgumentException` otherwise (no silent clamping).
  - Helper `getEffectiveAllowedDecimals(): int`.
- **Filament UOM Resource (`UnitOfMeasureForm.php`, `UnitOfMeasuresTable.php`):** Live `allow_decimals` toggle + conditional required `allowed_decimals` (`integer`, `minValue(1)`, `maxValue(3)`) with EN/AR `helperText()`, plus localized table badge/columns.

### 6.2 Shared Stateless `UnitOfMeasureService` (`app/Services/UnitOfMeasureService.php`)

- **Request-scoped memoization:** Uses Laravel `Context::remember("uom_validation_variant_{$variantId}", ...)` to load each variant + `unitOfMeasure` at most once per request/job (Octane-safe).
- **`validateQuantity(UnitOfMeasure $uom, float $qty, string $productName): ?string`:**
  - Uses `1e-6` (`0.000001`) tolerance (`abs($qty - round($qty, $decimals)) > 1e-6`) to ignore IEEE-754 float noise (e.g. `0.30000000000000004`) while rejecting any real excess digit.
  - Returns localized `pos.uom_decimals_not_allowed` or `pos.uom_max_decimals_exceeded`.
- **`getQuantityStep(UnitOfMeasure $uom): string`:** Returns `'1'` for integer UOMs, `'0.1'` / `'0.01'` / `'0.001'` for `1` / `2` / `3` decimals.
- **`quantityRuleForVariant(?int $variantId)` & `quantityStepForVariant(?int $variantId)`:** Shared across `PosTerminal::validateCheckoutPayload()` (checkout & hold) and all Back-Office forms (`SaleInvoiceForm`, `PurchaseInvoiceForm`, `SaleReturnInvoiceForm`, `PurchaseReturnForm`, and `VariantsRelationManager` opening stock, `adjustStock`, and stock formatting).

### 6.3 POS Fractional Cart UX (`pos-terminal.blade.php`)

- Cart item quantity uses an editable numeric `<input>` (`setItemQty()`) with UOM-aware `:step`, `:min`, `:inputmode`, and `roundQty()`.
- Scanning/adding a decimal UOM item when `0 < stock < 1` initializes `qty` cleanly to `roundQty(product.stock, allowedDecimals)` (allowing the remaining fraction to be sold); integer UOMs with `0 < stock < 1` are blocked as unsellable.
- Re-scanning increments by `+1` and guards `(qty + 1) > stock`. `cartItemCount` rounds sums cleanly via `roundQty(..., 3)`.

---

## 7. QA Seeder Data, Application File Map & Test Suite Coverage

### 7.1 Deterministic QA Variants (`DemoDevelopmentDataSeeder::seedBarcodeEdgeCaseVariants()`)

Requires strict non-nullable `TaxClass $taxClass` and `UnitOfMeasure $uom` (only `?Brand $brand = null` is optional), creating 2 products and 5 Store 1 variants idempotently:
- `6280000000002` — Low Stock (`qty = 2`, active)
- `6280000000000` — Out of Stock (`qty = 0`, active)
- `6280000000099` — Inactive Variant (`qty = 10`, `variant.is_active = false`)
- `SKU-TEST-01` — Code-128 Alphanumeric (`qty = 25`, active)
- `6280000000098` — Active Variant Under Inactive Parent Product (`qty = 15`, `product.is_active = false`)

### 7.2 Core Application File Map

| Layer | File |
| :--- | :--- |
| **Migrations** | `database/migrations/2026_12_25_003129_add_tenant_columns_to_product_barcodes_table.php`, `database/migrations/2026_12_25_020443_add_decimal_support_to_units_of_measure_table.php` |
| **Enums & DTOs** | `app/Enums/BarcodeScanStatus.php`, `app/DTOs/BarcodeLookupResultDTO.php`, `app/DTOs/Pos/PosProductVariantDTO.php` |
| **Models** | `app/Models/ProductBarcode.php`, `app/Models/ProductVariant.php`, `app/Models/UnitOfMeasure.php` |
| **Services** | `app/Services/BarcodeLookupService.php`, `app/Services/UnitOfMeasureService.php`, `app/Services/PosCheckoutService.php` |
| **POS UI & Page** | `app/Filament/Pages/PosTerminal.php`, `resources/views/filament/pages/pos-terminal.blade.php`, `resources/js/types/livewire/pos-terminal.d.ts` |
| **Back-Office Forms** | `app/Filament/Helpers/BarcodeScannerInput.php`, `app/Filament/Resources/SaleInvoices/Schemas/SaleInvoiceForm.php`, `app/Filament/Resources/PurchaseInvoices/Schemas/PurchaseInvoiceForm.php`, `app/Filament/Resources/SaleReturnInvoices/Schemas/SaleReturnInvoiceForm.php`, `app/Filament/Resources/PurchaseReturns/Schemas/PurchaseReturnForm.php`, `app/Filament/Resources/Products/RelationManagers/VariantsRelationManager.php`, `app/Filament/Resources/UnitOfMeasures/Schemas/UnitOfMeasureForm.php`, `app/Filament/Resources/UnitOfMeasures/Tables/UnitOfMeasuresTable.php` |
| **Config & Seeders** | `config/company_unit_of_measurements.php`, `app/Actions/SeedDefaultStoreCatalogSettingsAction.php`, `database/seeders/DemoCompanySeeder.php`, `database/seeders/DemoDevelopmentDataSeeder.php`, `database/factories/UnitOfMeasureFactory.php` |
| **Translations** | `lang/en|ar/app.php`, `lang/en|ar/pos.php`, `lang/en|ar/unit_of_measure.php`, `lang/en|ar/sale_return.php`, `lang/en|ar/purchase_return.php` |

### 7.3 PHPUnit Test Suites

| Suite | Covers |
| :--- | :--- |
| `tests/Unit/Enums/BarcodeScanStatusTest.php` | 4-case backing values, `values()`, invalid string rejection |
| `tests/Unit/DTOs/PosProductVariantDTOTest.php` | 19-key `Arrayable` contract, `is_active` dual check, EN/AR parity, `toCartItemArray()` mapping |
| `tests/Unit/Services/BarcodeLookupServiceTest.php` | `normalize()`, multi-barcode, `$requireStock`/`$requireActive` matrix, store/company scoping, composite uniqueness, `0`-query blank guard |
| `tests/Unit/UnitOfMeasureTest.php` | `allow_decimals` casts, `getEffectiveAllowedDecimals()`, `saving()` `InvalidArgumentException` guards |
| `tests/Feature/PosTerminalBarcodeScanTest.php` | POS `#barcodeInput`/`#searchInput` split, RPC validation/auth/isolation, inactive & checkout-to-zero flows |
| `tests/Feature/PosTerminalFractionalQuantityTest.php` | Fractional POS scanning, `0 < stock < 1` clamping, decimal & integer checkout/hold rejection, draft resume |
| `tests/Feature/Filament/BackOfficeBarcodeScannerTest.php` | All 4 Back-Office forms, `app.*` warnings & `item_added` notifications, name-only return `product_search`, `'barcodes'` eager-load query count |
| `tests/Feature/Filament/VariantQuantityUxTest.php` | `VariantsRelationManager` create vs. edit locked wording & normalized unique barcode validation |
| `tests/Feature/DemoDevelopmentDataSeederTest.php` | QA barcode idempotency + `TypeError` orphan prevention on null `TaxClass`/`UnitOfMeasure` |

---

## Part II — Historical Decision Log (`BD-1` to `BD-15`)

## 8. Historical Decision Log (`BD-1` to `BD-15`)

| ID | Topic | Chosen Decision | Rejected Alternatives & Why |
| :--- | :--- | :--- | :--- |
| **BD-1** | **Multi-Tenant Barcode Uniqueness (`P2.1`)** | Added `company_id` + `store_id` to `product_barcodes` with composite `UNIQUE(company_id, store_id, barcode)` and auto-population in `ProductBarcode::booted()`. | **Global `UNIQUE(barcode)`** broke whenever two companies/stores sold the same EAN-13. **`UNIQUE(store_id, barcode)`** didn't include `company_id` cleanly. **Relying solely on `BelongsToStore`** failed for company-level admins (`store_id = null`) using Repeater forms and existing tests/seeders creating `ProductBarcode` directly. |
| **BD-2** | **Pre-Validation Barcode Normalization (`2.4`)** | Paired `ProductBarcode::barcode()` mutator with both `mutateStateForValidationUsing()` and `dehydrateStateUsing()` in `VariantsRelationManager`. | **`dehydrateStateUsing()` alone** in Filament v4 runs only on save, *after* validation — so `->unique()` failed to catch Arabic-Indic duplicates like `٦٢٨...` against `628...`. |
| **BD-3** | **POS Two-Input Split (`P2.2`)** | Split `#searchInput` into `#barcodeInput` (`F2`, barcode-only) + `#searchInput` (`F3`, name-only). | **Single shared input + burst-timing heuristics (`delta <= 80ms`)** caused false positives for fast touch-typists, concatenation bugs during rapid HID bursts, Code-128 search failures, and `out_of_stock` / `inactive` catalog grid clutter. |
| **BD-4** | **POS Store Switching (`2.5`)** | `changeStore()` updates session and runs full Livewire `$this->redirect(..., navigate: false)`. | **In-place `refreshStoreContext()`** risked stale `extraItemPresets`, in-flight `scanBarcode()` RPC races, and cross-store cart contamination. |
| **BD-5** | **Global Wedge Terminator & Modal Pause** | Hardware wedge listens for `Enter` terminator only; auto-pauses when any modal or editable input is focused and calls `preventDefault()` on Space (`3.7`). | **`Tab` terminator** conflicts with normal keyboard tab navigation across POS buttons. **Unconditional capture** steals keystrokes typed into modals like `F9` Sale Return lookup. |
| **BD-6** | **Inactive Items in POS & Held Drafts (`3.9`)** | Hide inactive items in normal browsing, show dimmed with `Inactive` badge on search, and block checkout/hold/held-draft finalization in `PosCheckoutService`. | **Hiding completely on search** confused cashiers into thinking an existing barcode was missing (`NotFound`). **Allowing held drafts to finalize deactivated items** violated store deactivation controls. Back-Office `SaleInvoiceService::finalize()` was left unchanged. |
| **BD-7** | **Pure Domain `BarcodeScanStatus` & `BarcodeLookupService`** | Keep `BarcodeScanStatus` strictly to 4 lookup cases (`Found`, `NotFound`, `Inactive`, `OutOfStock`); parameterize `lookup()` with `bool $requireStock = true` and `bool $requireActive = true`. | **7-case enum** polluted the domain lookup enum with HTTP auth/validation states. **Separate services per form** duplicated normalization and index logic; boolean gates cleanly serve POS (`true, true`), Purchase (`false, true`), and Returns (`false, false`). |
| **BD-8** | **Asymmetric POS Cart DTOs (`F.2`)** | Keep `CartItemDTO` (5 untrusted inputs Browser→Server) separate from `PosProductVariantDTO`; add `toCartItemArray()` mapping `id→variant_id` and `price→retail_price` for draft rehydration. | **Blind `...toArray()` spread** leaked mismatched keys (`id`/`price` vs `variant_id`/`retail_price`). **Single two-way 24-field DTO** bloated checkout payloads and blurred trusted DB pricing boundaries. **Extra `DraftCartItemDTO` class** added boilerplate for one mapping loop. |
| **BD-9** | **UOM Fail-Loudly Guard & Integer `Gram` (`P2.3`)** | Throw `InvalidArgumentException` in `UnitOfMeasure::saving()` if `allow_decimals = true` with `allowed_decimals < 1` or `> 3`; keep `Gram` and `Milliliter` whole-number (`false, 0`). | **Silently clamping `0 → 3`** on save surprised users and masked bugs; explicit validation + throwing on invalid model state fails loudly. `Gram` is sold in whole grams rather than fractional grams. |
| **BD-10** | **`Context::remember()` & `1e-6` Tolerance (`UnitOfMeasureService`)** | Memoize per-variant lookups via `Context::remember("uom_validation_variant_{$variantId}", ...)` and compare floats with `1e-6` tolerance. | **Laravel `once()`** caches by call-site file/line (ignoring closure-captured `$variantId`), causing cross-variant stale hits in loops/tests. **Exact `==` float comparison** breaks on IEEE-754 noise like `0.30000000000000004`. |
| **BD-11** | **Filament-Native `BarcodeScannerInput` & Return Toasts (`F.1`)** | Subclass `TextInput` with `app.*` defaults, fluent overrides (`->onFound()`, `->requireStock()`, `->requireActive()`), `Enter`-to-blur, and add `app.item_added` toasts to both return forms. | **Static helper taking `$langPrefix`** forced 8 implicit translation keys across every resource file and had a dead parameter. Return forms previously played audio with zero visual success toast. |
| **BD-12** | **Return `product_search` Name-Only Filter & Scope** | Keep `->options()` + `->preload()` on return forms while overriding typing search with server-side `getSearchResultsUsing()` (`fullNameSearch`), with no `limit(30)`. | **`options()->searchable()` alone** matched barcode badges inside the HTML labels (violating two-input separation). Adding `limit(30)` on a single original invoice risked hiding items on invoices with >30 lines. |
| **BD-13** | **Triage of `F.5` (`barcodes` Eager-Load Now vs Return `SUM` N+1 in V2)** | Ship `'barcodes'` eager-load in `SaleInvoiceForm` & `PurchaseInvoiceForm` immediately for V1; defer Return-form `withSum()` (`withFinalizedReturnedQuantity()`) to `out of scope for v1.md`. | **Optimizing Return `SUM` queries before V1 launch** touched core `SaleInvoiceItem`/`PurchaseInvoiceItem` quota methods and required heavy audit, whereas V1 invoices are small (`<= 50–100` items) and live SQL `SUM` is already 100% accurate. |
| **BD-14** | **Strict Non-Nullable QA Seeder Signature (`F.4`)** | Require non-nullable `TaxClass` and `UnitOfMeasure` on `DemoDevelopmentDataSeeder::seedBarcodeEdgeCaseVariants()` and guard the call site in `run()`. | **Early `return` guard with `?TaxClass`/`?UnitOfMeasure`** kept lying parameter types contradicting DB `NOT NULL` constraints and risked creating orphaned `Product` rows if `$uom` was `null`. |
| **BD-15** | **Camera & Scale (`20`/`21`) Barcodes Deferred to V2** | Exclude browser camera modal and deli/butcher scale barcode parsing from V1. | Premature for V1 launch scope; existing `BarcodeLookupService::lookup()` and `enqueueBarcodeScan()` already provide clean extension points when needed in V2. |
