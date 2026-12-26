# POS Core Architecture & Code Review Audit

> **Status Sync (Verified Against Live Codebase):** Active working items (**Still Open**, **Partially Fixed**, **Mostly Fixed**, **Still Dormant**) are kept at the top for step-by-step remediation. All **fully fixed** items are archived together in [Section 6](#6-completed--fully-fixed-archive) at the bottom.

**Reviewed Files:**
- [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php)
- [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php)
- [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php)

**Coupled Context Verified:**
- [SaleInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php), [ProductVariant.php](file:///d:/Herd/markt_pos/app/Models/ProductVariant.php), [CashShift.php](file:///d:/Herd/markt_pos/app/Models/CashShift.php), [CashShiftException.php](file:///d:/Herd/markt_pos/app/Exceptions/CashShiftException.php), [CashShiftsTable.php](file:///d:/Herd/markt_pos/app/Filament/Resources/CashShifts/Tables/CashShiftsTable.php), [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php), [BarcodeLookupService.php](file:///d:/Herd/markt_pos/app/Services/BarcodeLookupService.php), [sale_invoice_pos_rules.md](file:///d:/Herd/markt_pos/.z/doc/sale_invoice_pos_rules.md), [cash_shift_rules.md](file:///d:/Herd/markt_pos/.z/doc/cash_shift_rules.md), [barcode_and_uom_rules.md](file:///d:/Herd/markt_pos/.z/doc/barcode_and_uom_rules.md), and cash shift migrations.

> [!NOTE]
> Overall, the core architecture is strong: transaction boundaries are mostly clean, blind cash counts are properly enforced server-side (`canViewShiftSummary`), `open_lock` DB uniqueness is cleanly modeled, and Laravel Octane safety is respected (stateless services).

---

## 1. Critical Bugs (Remaining Active Items)

### 1.5 Raw Exception Messages (`$e->getMessage()`) Exposed Directly to Users Across `PosTerminal` — `PARTIALLY FIXED`
- **Fixed:** Newer/updated `PosTerminal` RPCs now call `logUnexpectedException()` and return `__('pos.unexpected_error')` (while `getExtraItemPresets()` returns a safe localized hint):
  - `scanBarcode` ([L414-L418](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L414-L418)), `holdAndResumeDraft` ([L672-L814](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L672-L814)), `openCashShift` ([L1313-L1376](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1313-L1376)), `recordCashMovement` ([L1378-L1467](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1378-L1467)), `closeCashShift` ([L1469-L1559](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1469-L1559)), `lookupReturnableInvoice` ([L1561-L1629](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1561-L1629)), and `getRecentReturnableInvoices` ([L1631-L1668](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1631-L1668)).
- **Still Open:** The 9 remaining older methods still return raw `$e->getMessage()` directly to toasts and/or `RpcResponse::error()`:
  - `changeStore` ([L296](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L296)), `processCheckout` ([L508](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L508)), `holdCart` ([L623](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L623)), `createShippingDestination` ([L922-L985](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L922-L985)), `createCustomer` ([L999-L1055](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L999-L1055)), `getHeldInvoices` ([L1102-L1140](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1102-L1140)), `fetchDraftInvoice` ([L1150-L1192](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1150-L1192)), `discardDraftInvoice` ([L1206-L1246](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1206-L1246)), and `getLocalizedCartLabels` ([L1259-L1305](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1259-L1305)).
- **Still Open (Root Cause):** [InsufficientStockException.php](file:///d:/Herd/markt_pos/app/Exceptions/InsufficientStockException.php#L12) and [SaleInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php#L102) business-rule violations still throw `\RuntimeException` instead of extending `BusinessLogicException`, forcing `processCheckout()`/`holdCart()` to catch them in `catch (Throwable $e)`.

### 1.6 Missing `#[Locked]` on Server-Owned Livewire Properties (DoS via `$perPage`) — `PARTIALLY FIXED`
- **Where:** [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L74-L105)
- **Fixed:** `$requireOpenShift`, `$backOfficeRequireOpenShift`, `$activeShift`, and `$activeShiftMovements` are now `#[Locked]` (alongside `$storeId`).
- **Still Open:** `$perPage` ([L105](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L105)) is still unlocked (a client can still call `$wire.set('perPage', 1000000)` to trigger a heavy query DoS), along with `$storeName`, `$currencySymbol`, `$storeList`, `$categoryList`, `$customerList`, `$shippingDestinationList`, `$paymentMethodList`, and `$heldCartsCount`. Also, dead `public bool $isProcessing = false` ([L74](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L74)) is still present on the PHP side.

---

## 2. High-Impact Edge Cases, Validation Gaps & Side Effects (Remaining Active Items)

### 2.1 [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php)
1. **\$0.00 Movement Allowed via Sub-Cent Input — `MOSTLY FIXED`:**
   - **Fixed:** [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L142-L146) now computes `$roundedAmount = round($amount, 2)` *before* checking `if ($roundedAmount <= 0)`. [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1325-L1485) enforces `'decimal:0,2'`, `'min:0.01'` (movements), and `'max:999999999.99'`, rejecting `0.004`, `12.345`, and `1e3` (verified in `CashShiftServiceTest` and `PosTerminalCashShiftTest`).
   - **Minor gap left:** `openShift()`, `recordMovement()`, and `closeShift()` still do not guard with `is_finite(...)` for direct PHP callers passing `INF`/`NAN`.
2. **Whitespace-Only `$reason` Saved Directly via Service — `STILL OPEN`:**
   - [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L148): `$reason = trim($reason)` is still not checked for emptiness (`if ($reason === '')`).
3. **Implicit `company_id` Reliance on `auth()` in `openShift()` — `STILL OPEN`:**
   - [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L115-L124) still omits `'company_id'` (relying on `BelongsToCompany`'s `creating` hook) and still does not check `Store::query()->active()->findOrFail($storeId)`.
4. **InnoDB `REPEATABLE READ` Snapshot Nuance in `closeShift()` → `getShiftBreakdown()` — `STILL OPEN`:**
   - [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L250-L430): `summarizeSales()`, `summarizeCashMovements()`, and `summarizeReturns()` still execute non-locking `SELECT` queries without `sharedLock()` / `lockForUpdate()`.

### 2.2 [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php)
1. **Deadlock Risk, Unnecessary Locking, Active-Flag Gap & Lazy Load in `saveDraftInvoice()` — `PARTIALLY FIXED`:**
   - **Fixed:** [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L198-L219) now eager-loads `->with('product')` (eliminating the lazy load on `$variant->full_qualified_name`) and enforces `$variant->isFullyActive()` (blocking inactive variants and variants under inactive products during checkout, hold, and held-draft finalization).
   - **Still Open:** `ProductVariant::whereIn('id', $variantIds)->with('product')->filterByStore($storeId)->lockForUpdate()->get()` ([L198-L203](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L198-L203)) still lacks `->orderBy('id')` and still acquires `lockForUpdate()` on `product_variants` during `holdCart()`.
2. **`discardDraftInvoice()` Throws Raw `ModelNotFoundException` — `STILL OPEN`:**
   - [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L459-L464) still uses `->draft()->firstOrFail()` instead of throwing localized `DraftInvoiceUnavailableException`.
3. **Implicit `auth()` Coupling — `PARTIALLY FIXED`:**
   - **Fixed:** `checkout()` ([L67](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L67)) now accepts `int $userId` and passes it to `CashShiftService` and `SaleInvoiceService::finalize()`.
   - **Still Open:** `holdCart()` ([L104](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L104)) and `saveDraftInvoice()` ([L130](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L130), [L193](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L193)) still read `auth()->user()->id` without a null check or `?int $userId` parameter.
4. **Silently Dropped Missing Variants on Draft Rehydration — `STILL OPEN`:**
   - [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L378-L381) still `continue`s silently if `$item->variant` is null (deleted/inaccessible), without returning a warning flag to the cashier (though `has_inactive_warning` was added for inactive variants).
5. **Forward N+1 Trap on Product Images — `STILL DORMANT`:**
   - [PosProductVariantDTO.php](file:///d:/Herd/markt_pos/app/DTOs/Pos/PosProductVariantDTO.php#L48) still checks `method_exists($product, 'getFirstMediaUrl')`, and [Product.php](file:///d:/Herd/markt_pos/app/Models/Product.php) still does not use `InteractsWithMedia`. Safe today, but `product.media` should be eager-loaded whenever media is enabled on `Product`.

### 2.3 [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php) (+ Alpine Interaction Side Effects)
1. **Duplicate Customer & Shipping Destination Entries After Quick-Create — `STILL OPEN`:**
   - [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L968) and [#L1038](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1038) append `$result` to `$this->shippingDestinationList[]` and `$this->customerList[]`.
   - [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php#L3142) and [#L3964](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php#L3964) **still** also call `this.customers.push(created)` and `this.shippingDestinations.push(created)` on the same `$wire` array getter, duplicating the newly created item twice in the dropdown.
3. **Store Switch (`changeStore`) Leaves Stale Filters & Presets — `MOSTLY FIXED`:**
   - **Fixed:** [PosTerminal::changeStore()](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L284) now calls `$this->redirect(static::getUrl(), navigate: false)`, and [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php#L137) no longer calls `clearCart()` synchronously before the server confirms the store switch—clearing `$categoryId`, `$search`, and `extraItemPresets` cleanly on reload (`BD-4`).
   - **Still Open:** `stores()` ([L1940](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1940)), `changeStore()` ([L266](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L266)), and `resolvePersistedStoreId()` ([L1795](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1795)) still do not filter `Store::query()->active()` (`HasActiveScope` is a local scope).
4. **Validation Gaps in `validateCheckoutPayload()` & `createShippingDestination()` — `STILL OPEN`:**
   - [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L826-L875) and [`createShippingDestination()`](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L922-L945):
     - Still no `max:100` when `discount_type === 'percentage'` on `cart.*.discount_amount` or `meta.global_discount_amount`.
     - `meta.extra_items.*.amount` still uses `'min:0'` instead of `'gt:0'` (documented as a known nuance in `sale_invoice_pos_rules.md` Section 6.1).
     - Still missing upper bounds (`max:999999999.99`) on checkout monetary amounts and `createShippingDestination` `cost`.
     - `meta.draft_invoice_id` still omits `->where('store_id', $storeId)`.
5. **UX Copy & Double-Error Glitches — `MOSTLY FIXED`:**
   - **Fixed:** `recordCashMovement()` ([L1415](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1415)) now returns `__('cash_shift.cannot_modify_closed_shift')` instead of `open_shift_required`.
   - **Fixed:** `scanBarcode`, `openCashShift`, `recordCashMovement`, `closeCashShift`, `lookupReturnableInvoice`, and `getRecentReturnableInvoices` all pass `sendNotification: false` to `authorizeAction()`, eliminating double-error toast + modal banner rendering.
   - **Fixed:** Barcode & catalog search were cleanly split (`BD-3`, `BD-6`): [BarcodeLookupService](file:///d:/Herd/markt_pos/app/Services/BarcodeLookupService.php) handles alphanumeric and Arabic-Indic barcodes and checks `$variant->isFullyActive()`, while [paginatedVariants()](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1956-L1985) filters both `ProductVariant::active()` and `Product::active()` during normal browsing and intentionally surfaces inactive matches with an `Inactive` card when searching.
   - **Still Open:** Updating an existing held draft in `holdCart` ([L581](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L581)) and `holdAndResumeDraft` ([L749](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L749)) still displays `__('pos.draft_invoice_created', ...)`, and `createShippingDestination` ([L924](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L924)) / `createCustomer` ([L1001](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1001)) still omit `sendNotification: false`.
6. **Livewire Scaling Bottleneck (`$customerList`) — `STILL OPEN`:**
   - [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L88), [#L1933-L1938](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1933-L1938): Still loads all active customers into a public Livewire property with no limit.
7. **SuperAdmin Defensive Guard — `STILL OPEN`:**
   - [PosTerminal::canAccess()](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L154) still allows `isSuperAdmin()` with `company_id = null`, while [refreshStoreContext()](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1815) accesses `$this->user->company->currency_symbol ?? '$'` without `?->`.

---

## 3. Error Logging & Observability Audit (Remaining Active Items)

1. **No `report($e)` on Unexpected Failures & Missing Tenant Context — `PARTIALLY FIXED`:**
   - **Fixed:** [PosTerminal::logUnexpectedException()](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1744-L1756) now attaches `company_id`, `store_id`, `user_id`, `exception`, `error`, and `trace`, and calls `report($e)`. It is used across `scanBarcode`, `holdAndResumeDraft`, `openCashShift`, `recordCashMovement`, `closeCashShift`, `lookupReturnableInvoice`, and `getRecentReturnableInvoices`.
   - **Still Open:** The 10 older `Log::error` blocks (`changeStore`, `processCheckout`, `holdCart`, `createShippingDestination`, `createCustomer`, `getExtraItemPresets`, `getHeldInvoices`, `fetchDraftInvoice`, `discardDraftInvoice`, `getLocalizedCartLabels`) still do not use `logUnexpectedException()` or call `report($e)`, and omit `company_id`, `user_id`, and `exception`.
2. **False-Positive `Log::error` Noise (`select_store_first`) — `PARTIALLY FIXED`:**
   - **Fixed:** `scanBarcode`, `holdAndResumeDraft`, `openCashShift`, `recordCashMovement`, `closeCashShift`, `lookupReturnableInvoice`, `getRecentReturnableInvoices`, `getHeldInvoices`, `fetchDraftInvoice`, `discardDraftInvoice`, and `getLocalizedCartLabels` all guard `! $this->storeId` before/without `Log::error`.
   - **Still Open:** `processCheckout` ([L449](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L449)) and `holdCart` ([L565](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L565)) still `throw new Exception(__('pos.select_store_first'))` inside `try`, logging a stack-trace error.
3. **Silent Conflict / Concurrency Events — `PARTIALLY FIXED`:**
   - **Fixed:** `holdAndResumeDraft`, Cash Shift RPCs (`openCashShift`, `recordCashMovement`, `closeCashShift`), `CashShiftsTable::makeForceCloseAction()`, and `FinalizeActionRunner` now log `Log::warning(...)` with tenant/entity context on `BusinessLogicException` conflicts.
   - **Still Open:** `BusinessLogicException` catches in `processCheckout`, `holdCart`, and `fetchDraftInvoice` still log nothing on conflicts (e.g., `DraftInvoiceUnavailableException::alreadySettled()` or `CashShiftException::openShiftRequired()`).
5. **No Deadlock Retry (`attempts: 3`) on Contended Transactions — `PARTIALLY FIXED`:**
   - **Fixed:** [PosCheckoutService::checkout()](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L91), [SaleInvoiceService::finalize()](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php#L356), and [SaleInvoiceService::finalizeReturn()](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php#L575) now use `DB::transaction(..., 3)`.
   - **Still Open:** [CashShiftService::closeShift()](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L480) still uses `DB::transaction(...)` with default `attempts = 1`.

---

## 4. Architecture & Engineering Balance (Over / Under-Engineering Check)

- **Not over-engineered:** `CashShiftService` and `PosCheckoutService` remain right-sized, readable, stateless, and free of unnecessary abstractions.
- **Where `PosTerminal.php` is still under-refactored (now 1,993 lines):**
  1. **Extracted & partially adopted:** `sanitizeValidatedInput()` ([L1731](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1731)) and `logUnexpectedException()` ([L1744](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1744)) were extracted and are used by the newer/shift/scan/return methods (and now `holdAndResumeDraft`)—but the 10 older `Log::error` blocks still need to be migrated to `logUnexpectedException()`.
  2. **Copy-pasted orchestration remains** across `processCheckout()`, `holdCart()`, and Step 1 of `holdAndResumeDraft()`.
  3. **Cohesive modularization (optional, pragmatic):** Splitting `PosTerminal.php` into 2–3 Livewire traits (e.g., `InteractsWithCashShifts`, `InteractsWithHeldCarts`) has not been done yet.

---

## 5. Remaining Remediation Roadmap

### Batch 1 — Critical Correctness & Security
- [ ] Stop leaking raw `$e->getMessage()` in the remaining 9 `PosTerminal` `catch (Throwable)` blocks (7 methods **done**), and unify `InsufficientStockException` + `SaleInvoiceService` business rules under `BusinessLogicException`.
- [ ] Add `#[Locked]` to `$perPage` and remaining server-owned Livewire properties (shift state properties **done**), remove dead `$isProcessing`, and remove duplicate customer/destination `.push()` in [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php).
- [ ] Complete remaining `PosCheckoutService::saveDraftInvoice()` locking improvements (`->orderBy('id')`, skip `lockForUpdate()` on `holdCart()`, pass `?int $userId`).
- [ ] Complete remaining `CashShiftService` guards (`is_finite()`, empty `$reason` check, explicit `company_id` / `Store::active()` in `openShift()`).

### Batch 2 — Logging, Observability & Edge-Case Hardening
- [ ] Migrate the remaining 10 `PosTerminal` `Log::error` blocks to `logUnexpectedException()`, remove `select_store_first` `throw new Exception(...)` noise in `processCheckout`/`holdCart`, and add `Log::warning` on checkout/hold/fetch conflicts.
- [ ] Update `discardDraftInvoice()` to throw localized `DraftInvoiceUnavailableException`.
- [ ] Filter `Store::active()` in `stores()`, `changeStore()`, and `resolvePersistedStoreId()`; fix percentage `max:100`, `extra_items.amount` `gt:0`, numeric `max:` bounds, `draft_invoice_id` store scope, draft-update toast copy, and `sendNotification: false` on `createCustomer`/`createShippingDestination`.
- [ ] Add `DB::transaction(..., 3)` in `CashShiftService::closeShift()` & locking/current-read option in `getShiftBreakdown()`.

### Batch 3 — Cleanup & Comprehensive PHPUnit Coverage
- [ ] Deduplicate checkout/hold orchestration in [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php).
- [ ] Add PHPUnit tests for remaining open bugs: `discardDraftInvoice` race and raw error sanitization on older `PosTerminal` methods.

---

## 6. Completed / Fully Fixed Archive

### 1.1 Wholesale-Disabled Variant `$0.00` Checkout — `FIXED`
- **Resolution:** Enforced `$variant->wholesale_enabled` authoritatively when `price_type === PriceType::Wholesale` across:
  - [SaleInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php#L150) (`processLineItems()`) and [#L330](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php#L330) (`finalize()`, protecting stale drafts even if finalized without recalculation);
  - [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L223) (`saveDraftInvoice()`);
  - Localized EN/AR `sale_invoice.wholesale_not_enabled` messages ([lang/en/sale_invoice.php](file:///d:/Herd/markt_pos/lang/en/sale_invoice.php#L107), [lang/ar/sale_invoice.php](file:///d:/Herd/markt_pos/lang/ar/sale_invoice.php#L106)).
- **Tests:** Verified in `PosTerminalTest::test_pos_checkout_and_hold_reject_wholesale_when_wholesale_is_disabled` and `SaleInvoiceServiceTest::test_recalculate_totals_and_finalize_throw_when_wholesale_is_disabled`.

### 1.2 Duplicate `variant_id` Lines Bypass Stock Validation in `saveDraftInvoice()` — `FIXED`
- **Resolution:**
  - Added `'distinct'` to `'cart.*.variant_id'` in [PosTerminal::validateCheckoutPayload()](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L838) so POS payloads with duplicate lines are rejected at validation.
  - Added a fail-fast duplicate `variantId` guard at the top of [PosCheckoutService::saveDraftInvoice()](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L136-L144) (throwing `ValidationException` with `sale_invoice.duplicate_barcode` before creating/updating any draft or locking rows), enforcing one line per variant across all direct service callers as well, and keeping stock comparison rounded once at the end (`round($quantity, 3) > round((float) $variant->quantity, 3)` at [#L231](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L231)).
  - *(Decision Log — Option A, 2026-12-26: Rejected iterative accumulation + multi-row creation because one line per `variant_id` is an invariant across POS and Back-Office, iterative `round(..., 3)` risks rounding drift, and merging duplicate lines with different `price_type`/`discount` values is ambiguous. Stock comparison rounds once at the end.)*
  - *(Note: Converting `InsufficientStockException` to extend `BusinessLogicException` remains tracked under item 1.5.)*
- **Tests:** Verified in `PosTerminalTest::test_pos_and_checkout_service_reject_duplicate_variant_ids` (covering both within-stock and overflow duplicate lines on `PosTerminal` and `PosCheckoutService`, plus exact `0.3` fractional stock checkout).

### 1.3 `openShift()` Race Condition Leaks Raw SQL `UniqueConstraintViolationException` — `FIXED`
- **Where:** [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L109-L135)
- **Resolution:** `openShift()` wraps `DB::transaction(...)` in `try/catch (UniqueConstraintViolationException $e)`, verifies the `cash_shifts_open_lock_unique` violation (or `activeShiftQuery()->exists()`), and translates it cleanly into `CashShiftException::alreadyHasOpenShift()`.
- **Tests:** Verified in [CashShiftServiceTest.php](file:///d:/Herd/markt_pos/tests/Feature/CashShiftServiceTest.php#L490-L514).

### 1.4 `holdAndResumeDraft()` DB↔UI Desynchronization (Orphan Held Carts on Resume Failure) — `FIXED`
- **Where:** [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L632-L814) and [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php#L4377-L4398)
- **Product Decision (Option 1 — Partial Success UX, 2026-12-26):**
  - Rejected rolling back `Cart A`'s hold in a single transaction when `Draft B` is unavailable—the cashier intended to park `Cart A` and move on, so aborting Step 1 forces an unnecessary second manual Hold (`F8`).
  - Kept two-step separation: if Step 1 (`holdCart()`) fails, nothing is committed (`data: null`) and `Cart A` stays on screen; once Step 1 commits, Step 2 (`getDraftInvoiceForRehydration()`) failures still return `held_invoice_id` alongside `resumed_draft: null` with a warning toast and `Log::warning` / `logUnexpectedException()`.
  - Updated `conflictHoldActiveAndResume()` in [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php#L4377-L4398) to print the held slip (if `shouldPrintHeldSlip`, resetting it afterward), call `clearCart()`, and clear `pendingResumeDraftId` whenever `held_invoice_id` is returned—keeping the register 100% synced with the database.
  - Replaced the misleading *"Atomically..."* docblock in [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L632-L641).
- **Tests:** Verified in `PosTerminalTest::test_hold_and_resume_draft_fails_gracefully_when_resume_target_is_not_found`, `PosTerminalTest::test_hold_and_resume_draft_keeps_held_cart_when_target_draft_was_already_finalized`, `PosTerminalTest::test_hold_and_resume_draft_fails_when_validation_fails`, and `PosTerminalPermissionsTest`.

### 2.1.5 Silent Monetary Drop When New `PaymentMethod` or `CashMovementType` Cases Are Added — `FIXED`
- **Where:** [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L250-L430)
- **Resolution:** `summarizeSales()`, `summarizeCashMovements()`, and `summarizeReturns()` dynamically initialize maps from `PaymentMethod::cases()` and `CashMovementType::cases()`, derive direction via `$type->isInflow()`, read raw DB values via `getRawOriginal(...)`, and fail loudly with `\RuntimeException` on unrecognized or missing enum values.

### 2.1.6 Dead Code `CashShiftException::storeMismatch()` — `FIXED`
- **Where:** [CashShiftException.php](file:///d:/Herd/markt_pos/app/Exceptions/CashShiftException.php)
- **Resolution:** Removed unused `storeMismatch()` factory method.

### 2.3.2 Stale `$this->requireOpenShift` After Store Setting Changes — `FIXED`
- **Where:** [PosTerminal::refreshActiveShiftState()](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1850-L1856)
- **Resolution:** Queries `Store` and refreshes both `$this->requireOpenShift` and `$this->backOfficeRequireOpenShift` whenever shift state refreshes.

### 3.4 (Original 3.5) 100% Ghost Error in Force Close (`CashShiftsTable.php`) — `FIXED`
- **Where:** [CashShiftsTable::makeForceCloseAction()](file:///d:/Herd/markt_pos/app/Filament/Resources/CashShifts/Tables/CashShiftsTable.php#L360-L397)
- **Resolution:** Logs `Log::warning('Force Close Cash Shift Conflict', ...)` on `BusinessLogicException` and `Log::error('Force Close Cash Shift Failed', ...)` + `report($e)` + `__('pos.unexpected_error')` on `Throwable`, before throwing `(new Halt)->rollBackDatabaseTransaction(true)`.
