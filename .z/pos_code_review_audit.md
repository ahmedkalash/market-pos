# POS Core Architecture, Code Review Audit & Decision Log

> **Last Updated:** 2026-12-27
>
> **Purpose & Status Sync (Verified Against Live Codebase):** This file is both the **active remediation tracker** and the **living architecture documentation & historical decision log** for POS Core (`PosTerminal` + 7 `Concerns\PosTerminal\*` traits, `CashShiftService`, `PosCheckoutService`, and coupled Invoice/Return services & Filament action infrastructure). Active items (**Still Open**, **Partially Fixed**, **Mostly Fixed**) live in **Sections 1–5**; completed or intentionally skipped items live in **Section 6**; architectural decisions and rejected alternatives live in **Section 7 (`AR-1` to `AR-10`)**.
>
> **For Future Developers & Fresh AI Sessions:** Read **Section 7 (Historical Decision Log `AR-1`–`AR-10`)** before refactoring, consolidating traits, changing `$slug`/getter overrides on `PosTerminal`, or changing `BusinessLogicException` / `holdAndResumeDraft()` / `CashShiftService` behavior. Intentional architectural choices documented there are **not bugs** and must not be undone without explicit approval.

**Reviewed Core Files:**
- [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php) (53-line Livewire Page shell composed from 7 cohesive `Concerns\PosTerminal\*` traits + `WithPagination`):
  - [ComponentSettings.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/ComponentSettings.php)
  - [Authorization.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/Authorization.php)
  - [Validation.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/Validation.php)
  - [InteractsWithPosExecution.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/InteractsWithPosExecution.php)
  - [ManagesPosStoreAndCatalog.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/ManagesPosStoreAndCatalog.php)
  - [HandlesPosCheckoutAndDrafts.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/HandlesPosCheckoutAndDrafts.php)
  - [HandlesPosCashShifts.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/HandlesPosCashShifts.php)
  - [HandlesPosSaleReturns.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/HandlesPosSaleReturns.php)
- [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php)
- [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php)

**Coupled Context Verified:**
- [SaleInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php), [PurchaseInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/PurchaseInvoiceService.php), [ProductVariant.php](file:///d:/Herd/markt_pos/app/Models/ProductVariant.php), [CashShift.php](file:///d:/Herd/markt_pos/app/Models/CashShift.php), [CashShiftException.php](file:///d:/Herd/markt_pos/app/Exceptions/CashShiftException.php), [FinalizeActionRunner.php](file:///d:/Herd/markt_pos/app/Support/FinalizeActionRunner.php), [bootstrap/app.php](file:///d:/Herd/markt_pos/bootstrap/app.php), [CashShiftsTable.php](file:///d:/Herd/markt_pos/app/Filament/Resources/CashShifts/Tables/CashShiftsTable.php), [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php), [BarcodeLookupService.php](file:///d:/Herd/markt_pos/app/Services/BarcodeLookupService.php), [sale_invoice_pos_rules.md](file:///d:/Herd/markt_pos/.z/doc/sale_invoice_pos_rules.md), [cash_shift_rules.md](file:///d:/Herd/markt_pos/.z/doc/cash_shift_rules.md), and [barcode_and_uom_rules.md](file:///d:/Herd/markt_pos/.z/doc/barcode_and_uom_rules.md).

> [!NOTE]
> Overall, the core architecture is strong: transaction boundaries are clean, blind cash counts are properly enforced server-side (`canViewShiftSummary`), `open_lock` DB uniqueness is cleanly modeled, Laravel Octane safety is respected (stateless services), exception handling uses a 3-tier hierarchy (`BusinessLogicException` / `ValidationException` / `Throwable`), and `PosTerminal` is cleanly modularized into single-responsibility traits backed by exhaustive runner/gap tests.

---

## 1. Critical Bugs (Remaining Active Items)

> [!TIP]
> All Section 1 Critical Bugs (**1.1 – 1.6**) have been resolved and archived in [Section 6](#6-completed--fully-fixed-archive).

---

## 2. High-Impact Edge Cases, Validation Gaps & Side Effects (Remaining Active Items)

### 2.1 [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php)

> [!TIP]
> All Section 2.1 items (**2.1.1 – 2.1.6**, including intentionally skipped **2.1.4** per `AR-9`) are closed and archived in [Section 6](#6-completed--fully-fixed-archive). Only the `DB::transaction(..., 3)` retry enhancement on `closeShift()` remains active under **Section 3.5**.

### 2.2 [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php)

> [!TIP]
> Items **2.2.1**, **2.2.2**, **2.2.4**, and **2.2.5** are resolved and archived in [Section 6](#6-completed--fully-fixed-archive).

3. **Implicit `auth()` Coupling — `PARTIALLY FIXED`:**
   - **Fixed:** `checkout()` now accepts `int $userId` and passes it to `CashShiftService` and `SaleInvoiceService::finalize()`.
   - **Still Open:** `holdCart()` and `saveDraftInvoice()` still read `auth()->user()->id` without a null check or `?int $userId` parameter.

### 2.3 [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php) & Concerns (+ Alpine Interaction Side Effects)
1. **Duplicate Customer & Shipping Destination Entries After Quick-Create — `STILL OPEN`:**
   - [ManagesPosStoreAndCatalog.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/ManagesPosStoreAndCatalog.php#L244) and [#L306](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/ManagesPosStoreAndCatalog.php#L306) append `$result` to `$this->shippingDestinationList[]` and `$this->customerList[]`.
   - [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php#L3142) and [#L3964](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php#L3964) **still** also call `this.customers.push(created)` and `this.shippingDestinations.push(created)` on the same `$wire` array getter, duplicating the newly created item twice in the dropdown.
3. **Store Switch (`changeStore`) Leaves Stale Filters & Presets — `MOSTLY FIXED`:**
   - **Fixed:** [ManagesPosStoreAndCatalog::changeStore()](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/ManagesPosStoreAndCatalog.php#L74-L103) now calls `$this->redirect(static::getUrl(), navigate: false)`, and [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php#L137) no longer calls `clearCart()` synchronously before the server confirms the store switch—clearing `$categoryId`, `$search`, and `extraItemPresets` cleanly on reload (`BD-4`).
   - **Still Open:** `stores()` ([ManagesPosStoreAndCatalog.php:L423](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/ManagesPosStoreAndCatalog.php#L423)), `changeStore()` ([L74](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/ManagesPosStoreAndCatalog.php#L74)), and `resolvePersistedStoreId()` ([L324](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/ManagesPosStoreAndCatalog.php#L324)) still do not filter `Store::query()->active()` (`HasActiveScope` is a local scope).
4. **Validation Gaps in `validateCheckoutPayload()` & `createShippingDestination()` — `STILL OPEN`:**
   - [Validation::validateCheckoutPayload()](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/Validation.php#L38-L124) and [ManagesPosStoreAndCatalog::createShippingDestination()](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/ManagesPosStoreAndCatalog.php#L198-L254):
     - Still no `max:100` when `discount_type === 'percentage'` on `cart.*.discount_amount` or `meta.global_discount_amount`.
     - `meta.extra_items.*.amount` still uses `'min:0'` instead of `'gt:0'` (documented as a known nuance in `sale_invoice_pos_rules.md` Section 6.1).
     - Still missing upper bounds (`max:999999999.99`) on checkout monetary amounts and `createShippingDestination` `cost`.
     - `meta.draft_invoice_id` still omits `->where('store_id', $storeId)`.
5. **UX Copy & Double-Error Glitches — `MOSTLY FIXED`:**
   - **Fixed:** `recordCashMovement()` ([HandlesPosCashShifts.php:L86](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/HandlesPosCashShifts.php#L86)) now returns `__('cash_shift.cannot_modify_closed_shift')` instead of `open_shift_required`.
   - **Fixed:** `scanBarcode`, `openCashShift`, `recordCashMovement`, `closeCashShift`, `lookupReturnableInvoice`, `getRecentReturnableInvoices`, `createShippingDestination`, and `createCustomer` all pass `notifyOnError: false` (via `runPosRpc()` default), eliminating double-error toast + modal banner rendering.
   - **Fixed:** Barcode & catalog search were cleanly split (`BD-3`, `BD-6`): [BarcodeLookupService](file:///d:/Herd/markt_pos/app/Services/BarcodeLookupService.php) handles alphanumeric and Arabic-Indic barcodes and checks `$variant->isFullyActive()`, while [paginatedVariants()](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/ManagesPosStoreAndCatalog.php#L438-L466) filters both `ProductVariant::active()` and `Product::active()` during normal browsing and intentionally surfaces inactive matches with an `Inactive` card when searching.
   - **Still Open:** Updating an existing held draft in `holdCart` and `holdAndResumeDraft` still displays `__('pos.draft_invoice_created', ...)`.
6. **Livewire Scaling Bottleneck (`$customerList`) — `STILL OPEN`:**
   - [ManagesPosStoreAndCatalog.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/ManagesPosStoreAndCatalog.php#L43), [#L416-L421](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/ManagesPosStoreAndCatalog.php#L416-L421): Still loads all active customers into a public Livewire property with no limit.
7. **SuperAdmin Defensive Guard — `STILL OPEN`:**
   - [Authorization::canAccess()](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/Authorization.php#L15-L27) still allows `isSuperAdmin()` with `company_id = null`, while [ManagesPosStoreAndCatalog::refreshStoreContext()](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/ManagesPosStoreAndCatalog.php#L360) accesses `$this->user->company->currency_symbol ?? '$'` without `?->`.

---

## 3. Error Logging & Observability Audit (Remaining Active Items)

> [!TIP]
> Items **3.1 – 3.4** are now resolved and archived in [Section 6](#6-completed--fully-fixed-archive).

5. **No Deadlock Retry (`attempts: 3`) on Contended Transactions — `PARTIALLY FIXED`:**
   - **Fixed:** [PosCheckoutService::checkout()](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L91), [SaleInvoiceService::finalize()](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php), and [SaleInvoiceService::finalizeReturn()](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php) now use `DB::transaction(..., 3)`.
   - **Still Open:** [CashShiftService::closeShift()](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L480) still uses `DB::transaction(...)` with default `attempts = 1`.

---

## 4. Architecture & PosTerminal Living Structure

- **Services (`CashShiftService`, `PosCheckoutService`):** Right-sized, readable, stateless, and free of unnecessary abstractions.
- **Modularized [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php) Architecture (Completed — See Decision Log `AR-4`, `AR-5`, `AR-6`):**
  1. **Runners extracted & adopted (`InteractsWithPosExecution`):** `runPosAction()` and `runPosRpc()` unify authorization (`authorizeAction()`), store guards (`hasActiveStore()`), conflict warning logs (`handleBusinessLogicException()`), validation error formatting, sound feedback (`dispatchSound()`), and unexpected exception masking (`logUnexpectedException()`).
  2. **Pure trait-only modularization completed:** `PosTerminal.php` is now a **53-line** Livewire shell composing **7 cohesive traits** under `App\Filament\Concerns\PosTerminal\`:
     - `ComponentSettings` (`64 lines`) — Page getters (`getDefaultSlug()`, `getView()`, `getLayout()`, `getNavigation*()`, `getTitle()`, `getHeading()`, `getBreadcrumbs()`) and `SHORTCUTS`.
     - `Authorization` (`117 lines`) — `canAccess()`, 9 `#[Computed]` permission helpers, `authorizeAction()`, `hasAllPermissions()`.
     - `Validation` (`115 lines`) — `sanitizeValidatedInput()`, `validateCheckoutPayload()`.
     - `InteractsWithPosExecution` (`200 lines`) — `dispatchSound()`, `hasActiveStore()`, `runPosAction()`, `runPosRpc()`, `handleBusinessLogicException()`, `logUnexpectedException()`.
     - `ManagesPosStoreAndCatalog` (`484 lines`) — `#[Locked]` store/reference state, locale switch, catalog filtering/pagination, barcode scan, quick-create RPCs, and reference data loaders.
     - `HandlesPosCheckoutAndDrafts` — `#[Locked] $heldCartsCount`, `processCheckout()`, `holdCart()`, `holdAndResumeDraft()`, held-cart CRUD/rehydration (with `notifyIfDraftHasMissingItems()` warning toast), extra item presets, and `getLocalizedCartLabels()`.
     - `HandlesPosCashShifts` (`272 lines`) — `#[Locked]` shift state properties, `openCashShift()`, `recordCashMovement()`, `closeCashShift()`, `refreshActiveShiftState()`.
     - `HandlesPosSaleReturns` (`112 lines`) — `lookupReturnableInvoice()`, `getRecentReturnableInvoices()`, `formatReturnableInvoicePayload()`.
  3. **Minor remaining duplication (deferred to Batch 3):** Inline checkout/hold payload hydration (`$metaData['store_id']`, `CartItemDTO::fromArray`, `validateCheckoutPayload`, `heldCartsCount` refresh) still repeats across `processCheckout()`, `holdCart()`, and Step 1 of `holdAndResumeDraft()` inside `HandlesPosCheckoutAndDrafts`.

---

## 5. Remaining Remediation Roadmap

### Batch 1 — Critical Correctness & Security *(Next Up: Item 1 — `2.3.1`)*
- [ ] **NEXT (`2.3.1`):** Remove duplicate customer / shipping destination `.push()` in [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php#L3142) (`#L3964`).
- [ ] Pass `?int $userId` explicitly to [PosCheckoutService::holdCart()](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php) and `saveDraftInvoice()` (`2.2.3`), decoupling them from implicit `auth()`.
- [ ] Guard `$variant` nullability in [SaleInvoiceService::finalizeReturn()](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php#L532), [PurchaseInvoiceService::finalize()](file:///d:/Herd/markt_pos/app/Services/PurchaseInvoiceService.php#L183), and [PurchaseInvoiceService::finalizeReturn()](file:///d:/Herd/markt_pos/app/Services/PurchaseInvoiceService.php#L379) (`if (! $variant || ! $variant->product || ...)`) matching [SaleInvoiceService::finalize()](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php#L321) — currently a store-level user finalizing an invoice/return referencing a hidden cross-store variant crashes with `ErrorException: Attempt to read property "product" on null` instead of throwing `variantWrongStore`.

### Batch 2 — Transaction & Validation Edge-Case Hardening
- [ ] Filter `Store::active()` in `stores()`, `changeStore()`, and `resolvePersistedStoreId()`; fix percentage `max:100`, `extra_items.amount` `gt:0`, numeric `max:` bounds, `draft_invoice_id` store scope, and draft-update toast copy.
- [ ] Add `DB::transaction(..., 3)` retry in [CashShiftService::closeShift()](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php) (`3.5`; note `2.1.4` `sharedLock()` on `getShiftBreakdown()` was intentionally skipped per `AR-9`).

### Batch 3 — Cleanup & Comprehensive PHPUnit Coverage
- [ ] Deduplicate checkout/hold orchestration in [HandlesPosCheckoutAndDrafts.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/HandlesPosCheckoutAndDrafts.php).
- [ ] Add PHPUnit tests for remaining open bugs (e.g., remaining validation bounds, store active filtering, `$userId` decoupling).

### Deferred Architecture Discussions (Review Later)
- [ ] **Redesign / Rename [FinalizeActionRunner.php](file:///d:/Herd/markt_pos/app/Support/FinalizeActionRunner.php) (Naming & `operation` Parameter Smell):**
  - *Context:* Named `FinalizeActionRunner`, yet all 8 Create/Edit pages also call it for `recalculateTotals` by passing `operation: 'Recalculate'` ([L29](file:///d:/Herd/markt_pos/app/Support/FinalizeActionRunner.php#L29)), while "Create & Finalize" callers concatenate prefixes like `logContextPrefix: 'Sale Invoice Create &'` solely so `"{$logContextPrefix} {$operation} Rejected"` forms `'Sale Invoice Create & Finalize Rejected'`.
  - *Ideas to review:* Rename to a domain-accurate name (e.g. `FilamentActionRunner` or `TransactionalActionRunner`), replace the fragile `$logContextPrefix` + freeform string `$operation` concatenation (or make the full log label / a typed operation enum explicit, or expose dedicated `runFinalize()` / `runRecalculate()` helpers), and review whether `BusinessLogicException` should always show `$failureNotificationTitle` or allow `$e->getTitle()`.
- [ ] **Should `PurchaseReturnException` Be Split Out from [PurchaseInvoiceException.php](file:///d:/Herd/markt_pos/app/Exceptions/PurchaseInvoiceException.php)?**
  - *Context:* Both `PurchaseInvoice` and `PurchaseReturn` currently live in [PurchaseInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/PurchaseInvoiceService.php) and share [PurchaseInvoiceException.php](file:///d:/Herd/markt_pos/app/Exceptions/PurchaseInvoiceException.php) (`invoiceNoItemsOrExtras`, `invoiceVariantWrongStore` vs. `returnNoItemsOrExtras`, `returnVariantWrongStore`, `exceedsReturnableQuantity`), whereas sales has both [SaleInvoiceException.php](file:///d:/Herd/markt_pos/app/Exceptions/SaleInvoiceException.php) and [SaleReturnException.php](file:///d:/Herd/markt_pos/app/Exceptions/SaleReturnException.php).
  - *Trade-off to decide:* Keeping them unified is simple while no caller catches return rejections separately from invoice rejections (`BusinessLogicException` handles both). Splitting out `PurchaseReturnException` (matching the `PurchaseReturn` model name) removes `invoice*` / `return*` method prefixes and matches `SaleReturnException` symmetry if callers or purchase-return rules expand.

### Failing Tests Triage (Full Suite Triage + Live `PosTerminal` Re-verification)
> **Latest Batch Verification (2026-12-27, post `2.2.1`/`2.2.2`/`2.2.4`/`2.2.5` fixes):** `67 passed (1,141 assertions)` across `PosProductVariantDTOTest`, `PosTerminalCoverageGapsTest`, `PosTerminalExceptionRegressionTest`, `PosTerminalExceptionHandlingTest`, `PosTerminalRunPosRpcTest`, `PosTerminalRunPosActionTest`, and `PosTerminalPermissionsTest`. Previously verified **Focused `PosTerminal*` Suites (2026-12-26, post trait split):** `108 passed (1,488 assertions)` across all 12 focused suites (`PosTerminalRunPosActionTest`, `PosTerminalCoverageGapsTest`, `PosTerminalRunPosRpcTest`, `PosTerminalExceptionHandlingTest`, `PosTerminalExceptionRegressionTest`, `PosTerminalCashShiftTest`, `PosTerminalPermissionsTest`, `PosTerminalReturnTest`, `PosTerminalBarcodeScanTest`, `PosTerminalFractionalQuantityTest`, `PosTerminalLocaleTest`, `PosTerminalSoundTest`). `PosTerminalTest` (verified pre-split after `runPosAction`/`runPosRpc` refactor): `127 passed (691 assertions)`, with only the 3 pre-existing triage failures below.
- [ ] **1. Exception Title Mismatch in `PosTerminal` & `PosTerminalTest` (2 failing tests — UX behavior review deferred):**
  - `PosTerminalTest::test_checkout_and_hold_reject_global_discount_on_non_negotiable_variant` ([L4026](file:///d:/Herd/markt_pos/tests/Feature/PosTerminalTest.php#L4026))
  - `PosTerminalTest::test_checkout_rejects_stale_global_discount_breaching_minimum_total_and_accepts_valid_negotiable_discount` ([L4081](file:///d:/Herd/markt_pos/tests/Feature/PosTerminalTest.php#L4081))
  - *Symptom & UX Question:* Tests assert `Notification` title `__('pos.checkout_failed')` (`فشل الدفع`) / `__('pos.cart_hold_failed')`, whereas `SaleInvoiceException` carries `$title = __('sale_invoice.recalculate_failed')` / `__('sale_invoice.finalize_failed')`, and both [InteractsWithPosExecution::runPosAction()](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/InteractsWithPosExecution.php#L67) (`processCheckout` / `holdCart`) and Step 1 of [HandlesPosCheckoutAndDrafts::holdAndResumeDraft()](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/HandlesPosCheckoutAndDrafts.php#L279) currently display `$e->getTitle()` instead of the caller's `$failureTitle` (`__('pos.checkout_failed')` / `__('pos.cart_hold_failed')`). Decide later whether POS should override `$e->getTitle()` with its channel-specific failure title (except e.g. `InsufficientStockException`) or keep domain titles.
- [ ] **2. Pre-existing `PosTerminalTest` Pagination Failure (1 failing test):**
  - `PosTerminalTest::test_catalog_paginates_products_with_per_page_setting` ([L2506](file:///d:/Herd/markt_pos/tests/Feature/PosTerminalTest.php#L2506))
  - *Symptom:* `$viewData->perPage()` returns `10` instead of expected `3`.
- [ ] **3. Pre-existing `PrintInvoiceAuthorizationTest` Failures (3 failing tests):**
  - `PrintInvoiceAuthorizationTest::test_invalid_invoice_type_returns_404` ([L44](file:///d:/Herd/markt_pos/tests/Feature/Invoices/PrintInvoiceAuthorizationTest.php#L44)): `UnhandledMatchError: Unhandled match case 'invalid_type'` in [PrintInvoiceController.php](file:///d:/Herd/markt_pos/app/Http/Controllers/PrintInvoiceController.php#L64) returns `500` instead of `404`.
  - `PrintInvoiceAuthorizationTest::test_user_with_permission_can_print_sale_invoice` ([L76](file:///d:/Herd/markt_pos/tests/Feature/Invoices/PrintInvoiceAuthorizationTest.php#L76)): Expected `200`, received `403`.
  - `PrintInvoiceAuthorizationTest::test_user_cannot_print_invoice_from_another_company` ([L99](file:///d:/Herd/markt_pos/tests/Feature/Invoices/PrintInvoiceAuthorizationTest.php#L99)): Expected `404`, received `403`.
- [ ] **4. Pre-existing `LocaleServiceTest` Failures (4 failing tests):**
  - `LocaleServiceTest::test_it_resolves_locale_from_session` ([L37](file:///d:/Herd/markt_pos/tests/Unit/Services/LocaleServiceTest.php#L37)): Expected `'ar_EG'`, actual `'ar'`.
  - `LocaleServiceTest::test_it_ignores_header_if_session_empty` ([L50](file:///d:/Herd/markt_pos/tests/Unit/Services/LocaleServiceTest.php#L50)): Expected `'en_US'`, actual `'en'`.
  - `LocaleServiceTest::test_it_falls_back_to_config_locale` ([L64](file:///d:/Herd/markt_pos/tests/Unit/Services/LocaleServiceTest.php#L64)): Expected `'en_US'`, actual `'en'`.
  - `LocaleServiceTest::test_it_persists_locale_to_session` ([L71](file:///d:/Herd/markt_pos/tests/Unit/Services/LocaleServiceTest.php#L71)): Expected `'ar_EG'`, actual `'ar'`.

---

## 6. Completed / Fully Fixed Archive

### 1.1 Wholesale-Disabled Variant `$0.00` Checkout — `FIXED`
- **Resolution:** Enforced `$variant->wholesale_enabled` authoritatively when `price_type === PriceType::Wholesale` across [SaleInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php#L150) (`processLineItems()`) & [#L330](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php#L330) (`finalize()`), [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L223) (`saveDraftInvoice()`), and localized EN/AR `sale_invoice.wholesale_not_enabled` messages.
- **Tests:** `PosTerminalTest::test_pos_checkout_and_hold_reject_wholesale_when_wholesale_is_disabled`, `SaleInvoiceServiceTest::test_recalculate_totals_and_finalize_throw_when_wholesale_is_disabled`.

### 1.2 Duplicate `variant_id` Lines Bypass Stock Validation in `saveDraftInvoice()` — `FIXED` *(Decision `AR-1`)*
- **Resolution:** Added `'distinct'` to `'cart.*.variant_id'` in [Validation::validateCheckoutPayload()](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/Validation.php#L52), plus a fail-fast duplicate `variantId` guard in [PosCheckoutService::saveDraftInvoice()](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L136-L144) throwing `ValidationException` (`sale_invoice.duplicate_barcode`) before draft creation or row locking, and rounded stock comparison once at the end (`round($quantity, 3) > round((float) $variant->quantity, 3)` at [#L231](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L231)).
- **Tests:** `PosTerminalTest::test_pos_and_checkout_service_reject_duplicate_variant_ids`.

### 1.3 `openShift()` Race Condition Leaks Raw SQL `UniqueConstraintViolationException` — `FIXED`
- **Where:** [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L109-L135)
- **Resolution:** `openShift()` catches `UniqueConstraintViolationException`, verifies the `cash_shifts_open_lock_unique` violation (or `activeShiftQuery()->exists()`), and throws `CashShiftException::alreadyHasOpenShift()`.
- **Tests:** [CashShiftServiceTest.php](file:///d:/Herd/markt_pos/tests/Feature/CashShiftServiceTest.php#L490-L514).

### 1.4 `holdAndResumeDraft()` DB↔UI Desynchronization (Orphan Held Carts on Resume Failure) — `FIXED` *(Decision `AR-2`)*
- **Where:** [HandlesPosCheckoutAndDrafts::holdAndResumeDraft()](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/HandlesPosCheckoutAndDrafts.php#L244-L370) and [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php#L4377-L4398)
- **Resolution:** Preserved partial-success UX with `held_invoice_id` returned even when Step 2 fails (`resumed_draft: null`), warning notification + `Log::warning` / `logUnexpectedException()`, updated Alpine `conflictHoldActiveAndResume()` to print/clear on `held_invoice_id`, and cleaned docblock comments.
- **Tests:** `PosTerminalTest`, `PosTerminalPermissionsTest`, `PosTerminalExceptionRegressionTest`, and `PosTerminalCoverageGapsTest`.

### 1.5 Raw Exception Messages & Unified 3-Tier Exception Architecture (`BusinessLogicException`) — `FIXED` *(Decision `AR-3`)*
- **Where:** [BusinessLogicException.php](file:///d:/Herd/markt_pos/app/Exceptions/BusinessLogicException.php#L14), [InsufficientStockException.php](file:///d:/Herd/markt_pos/app/Exceptions/InsufficientStockException.php), [SaleInvoiceException.php](file:///d:/Herd/markt_pos/app/Exceptions/SaleInvoiceException.php), [SaleReturnException.php](file:///d:/Herd/markt_pos/app/Exceptions/SaleReturnException.php), [PurchaseInvoiceException.php](file:///d:/Herd/markt_pos/app/Exceptions/PurchaseInvoiceException.php), [CashShiftException.php](file:///d:/Herd/markt_pos/app/Exceptions/CashShiftException.php), [DraftInvoiceUnavailableException.php](file:///d:/Herd/markt_pos/app/Exceptions/DraftInvoiceUnavailableException.php), [bootstrap/app.php](file:///d:/Herd/markt_pos/bootstrap/app.php#L36-L62), [FinalizeActionRunner.php](file:///d:/Herd/markt_pos/app/Support/FinalizeActionRunner.php#L28-L83), [InteractsWithPosExecution.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/InteractsWithPosExecution.php), and all 8 Back-Office Create/Edit Invoice & Return pages.
- **Resolution:** Re-based `BusinessLogicException` on `\Exception` with `isConflict()`/`asConflict()`/`context()`/`withContext()` and LSB `: static` factories; migrated `InsufficientStockException` + `SaleInvoiceService` + `PurchaseInvoiceService` off raw `\RuntimeException`; configured `dontReport`, tenant context, and `422` `RpcResponse` JSON in `bootstrap/app.php`; unified Back-Office pages on `FinalizeActionRunner` and POS actions/RPCs on `runPosAction()`/`runPosRpc()`.
- **Tests:** `BusinessLogicExceptionHierarchyTest`, `BusinessLogicExceptionHandlerTest`, `DomainExceptionContractsTest`, `FinalizeActionRunnerTest`, `InvoiceExceptionRollbackUxTest`, `PosTerminalExceptionHandlingTest`, `PosTerminalExceptionRegressionTest`, `PosTerminalRunPosActionTest`, `PosTerminalRunPosRpcTest`.

### 1.6 Missing `#[Locked]` on Server-Owned Livewire Properties & Unused PHP `$isProcessing` — `FIXED`
- **Where:** [ManagesPosStoreAndCatalog.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/ManagesPosStoreAndCatalog.php#L34-L59), [HandlesPosCheckoutAndDrafts.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/HandlesPosCheckoutAndDrafts.php#L22-L23), and [HandlesPosCashShifts.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/HandlesPosCashShifts.php#L20-L32)
- **Resolution:** Marked all server-owned Livewire properties with `#[Locked]` (`$storeId`, `$storeName`, `$currencySymbol`, `$storeList`, `$categoryList`, `$customerList`, `$shippingDestinationList`, `$paymentMethodList`, `$perPage`, `$heldCartsCount`, alongside shift properties `$requireOpenShift`, `$backOfficeRequireOpenShift`, `$activeShift`, `$activeShiftMovements`), keeping only client filters `$search` and `$categoryId` writable. Removed unused `public bool $isProcessing = false` from PHP (verified Alpine uses its own local `isProcessing: false` at [pos-terminal.blade.php:L2699](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php#L2699)).
- **Tests:** Verified in `PosTerminalCoverageGapsTest::test_server_owned_pos_properties_are_locked_and_unused_php_is_processing_removed` and `PosTerminalCashShiftTest::test_locked_shift_properties_cannot_be_tampered_from_client`.

### 2.1.1 – 2.1.3 `CashShiftService` Validation, Active-Store & Tenant Context Guards — `FIXED` *(Decision `AR-8`)*
- **Where:** [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L109-L176), [CashShiftException.php](file:///d:/Herd/markt_pos/app/Exceptions/CashShiftException.php#L72-L78), [lang/en/cash_shift.php](file:///d:/Herd/markt_pos/lang/en/cash_shift.php#L130), and [lang/ar/cash_shift.php](file:///d:/Herd/markt_pos/lang/ar/cash_shift.php#L130)
- **Resolution:**
  - **2.1.1:** Rounded `$amount` before checking `<= 0` in `recordMovement()`, enforced `decimal:0,2` / `min:0.01` / `max:999999999.99` in `HandlesPosCashShifts`, and intentionally closed `is_finite()` without adding redundant checks (`AR-8`).
  - **2.1.2:** Added trimmed non-empty check in `recordMovement()` (`if ($reason === '') { throw CashShiftException::invalidReason(); }`) with bilingual EN/AR `cash_shift.invalid_reason` messages.
  - **2.1.3:** Resolved `$store = Store::query()->active()->findOrFail($storeId);` inside `openShift()` and passed `'company_id' => $store->company_id` explicitly on creation (working seamlessly in both authenticated requests and headless jobs/tests).
- **Tests:** Verified in `CashShiftServiceTest`, `DomainExceptionContractsTest`, and `PosTerminalCashShiftTest`.

### 2.1.4 InnoDB `REPEATABLE READ` Snapshot Nuance in `closeShift()` → `getShiftBreakdown()` — `CLOSED (INTENTIONALLY SKIPPED)` *(Decision `AR-9`)*
- **Where:** [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php) (`closeShift()` / `getShiftBreakdown()`)
- **Resolution:** Closed as intentionally skipped without adding `sharedLock()` or a `SERIALIZABLE`/`transaction` wrapper solely for UI reads (`AR-9`). In `closeShift()`, `$shift->lockForUpdate()` already locks the shift row before any plain `SELECT` in `getShiftBreakdown()` runs, and no callers wrap `closeShift()` inside an outer open transaction where stale snapshots could affect committed balances.

### 2.1.5 Silent Monetary Drop When New `PaymentMethod` or `CashMovementType` Cases Are Added — `FIXED`
- **Where:** [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L250-L430)
- **Resolution:** Dynamic enum-driven initialization (`PaymentMethod::cases()`, `CashMovementType::cases()`), `$type->isInflow()`, `getRawOriginal(...)`, and loud `\RuntimeException` on invalid values.

### 2.1.6 Dead Code `CashShiftException::storeMismatch()` — `FIXED`
- **Resolution:** Removed unused factory method from [CashShiftException.php](file:///d:/Herd/markt_pos/app/Exceptions/CashShiftException.php).

### 2.2.1 Deadlock Risk & Unnecessary Variant Locking in `PosCheckoutService::saveDraftInvoice()` — `FIXED` *(Decision `AR-10`)*
- **Where:** [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php) (`holdCart()`, `saveDraftInvoice()`)
- **Resolution:** Added `bool $lockVariants = true` to `saveDraftInvoice()`, passed `lockVariants: false` from `holdCart()` (since holding never deducts stock), and applied `->orderBy('id')->when($lockVariants, static fn ($query) => $query->lockForUpdate())` when loading variants so finalized checkouts always lock rows in deterministic ascending ID order and holds never block concurrent checkouts.
- **Tests:** `PosTerminalCoverageGapsTest::test_save_draft_invoice_orders_variants_and_skips_for_update_lock_when_holding_cart`.

### 2.2.2 `discardDraftInvoice()` Throws Raw `ModelNotFoundException` — `FIXED` *(Decision `AR-10`)*
- **Where:** [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php) (`discardDraftInvoice()`)
- **Resolution:** `discardDraftInvoice()` now locks the matching store-scoped `SaleInvoice` inside a transaction without filtering `->draft()` first: missing/cross-store drafts throw `DraftInvoiceUnavailableException::notFound()`, while already finalized/non-draft invoices throw `DraftInvoiceUnavailableException::alreadySettled()`.
- **Tests:** `PosTerminalCoverageGapsTest::test_discard_draft_invoice_throws_localized_domain_exceptions_when_missing_or_settled`, `PosTerminalExceptionRegressionTest::test_unmocked_pos_rpcs_enforce_real_conflicts_validation_and_rollback_public_lists`.

### 2.2.4 Missing Variant Notification on Draft Rehydration — `FIXED` *(Decision `AR-10`)*
- **Where:** [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php) (`getDraftInvoiceForRehydration()`), [HandlesPosCheckoutAndDrafts.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/HandlesPosCheckoutAndDrafts.php) (`notifyIfDraftHasMissingItems()`), [lang/en/pos.php](file:///d:/Herd/markt_pos/lang/en/pos.php), and [lang/ar/pos.php](file:///d:/Herd/markt_pos/lang/ar/pos.php)
- **Resolution:** `getDraftInvoiceForRehydration()` counts skipped `$item->variant === null` rows and returns `'has_missing_items_warning' => $missingItemsCount > 0` and `'missing_items_count' => $missingItemsCount`. Both `fetchDraftInvoice()` and Step 2 of `holdAndResumeDraft()` call `notifyIfDraftHasMissingItems()` to emit a warning Filament notification (`pos.draft_missing_items_title` / `pos.draft_missing_items_warning`) when lines were omitted.
- **Tests:** `PosTerminalCoverageGapsTest::test_draft_rehydration_warns_cashier_when_draft_items_are_missing_in_english_and_arabic`.

### 2.2.5 Dead Product Media Check in `PosProductVariantDTO` (Forward N+1 Trap) — `FIXED` *(Decision `AR-10`)*
- **Where:** [PosProductVariantDTO.php](file:///d:/Herd/markt_pos/app/DTOs/Pos/PosProductVariantDTO.php) (`fromModel()`)
- **Resolution:** Removed the speculative `method_exists($product, 'getFirstMediaUrl')` check and passed `image: null` (`Option A`). When product images are officially introduced later, eager-load `product.media` alongside enabling Spatie Media Library on `Product`.
- **Tests:** `PosProductVariantDTOTest`, `PosTerminalCoverageGapsTest::test_pos_product_variant_dto_resolves_null_image_without_extra_media_queries`.

### 2.3.2 Stale `$this->requireOpenShift` After Store Setting Changes — `FIXED`
- **Where:** [HandlesPosCashShifts::refreshActiveShiftState()](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/HandlesPosCashShifts.php#L211-L217)
- **Resolution:** Refreshes both `$this->requireOpenShift` and `$this->backOfficeRequireOpenShift` from `Store` whenever shift state refreshes.

### 3.1 – 3.4 Observability, `report($e)` Tenant Context, Store Guard Noise & Conflict Warning Logs — `FIXED` *(Decision `AR-4`)*
- **Where:** [InteractsWithPosExecution.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/InteractsWithPosExecution.php), [FinalizeActionRunner.php](file:///d:/Herd/markt_pos/app/Support/FinalizeActionRunner.php), [bootstrap/app.php](file:///d:/Herd/markt_pos/bootstrap/app.php#L36-L51), and [CashShiftsTable.php](file:///d:/Herd/markt_pos/app/Filament/Resources/CashShifts/Tables/CashShiftsTable.php#L360-L397)
- **Resolution:** Global `report($e)` context, `hasActiveStore()` pre-`try` guard, structured `Log::warning` conflict logging with merged entity/tenant context across `PosTerminal`, `FinalizeActionRunner`, and `CashShiftsTable::makeForceCloseAction()`, and comprehensive coverage in `PosTerminalRunPosRpcTest` + `PosTerminalRunPosActionTest` + `PosTerminalCoverageGapsTest`.

---

## 7. Historical Decision Log (`AR-1` to `AR-10`)

| ID | Topic | Chosen Decision | Rejected Alternatives & Why |
| :--- | :--- | :--- | :--- |
| **AR-1** | **Duplicate Variant Lines & Stock Rounding (`1.2`)** | Enforce one line per `variant_id` (`distinct` rule + fail-fast `ValidationException` in `PosCheckoutService::saveDraftInvoice()`), and round once at comparison (`round($quantity, 3) > round((float) $variant->quantity, 3)`). | **Merging/accumulating duplicate lines & creating multiple invoice rows:** One row per `variant_id` is an invariant across POS and Back-Office; merging conflicting `price_type`/`discount` values across duplicate rows is ambiguous, and rounding inside a loop introduces cumulative decimal drift. |
| **AR-2** | **Two-Step `holdAndResumeDraft()` Contract (`1.4`)** | Keep Step 1 (`holdCart`) and Step 2 (`getDraftInvoiceForRehydration`) in separate transactions; always return `held_invoice_id` alongside `resumed_draft: null` on Step 2 failure, dropping redundant `held_invoice_number`/`held_reference`. | **Wrapping both steps in one transaction (rolling back `Cart A`'s hold if `Draft B` fails):** Bad UX — the cashier intended to park `Cart A`; rolling back Step 1 loses the hold and forces an extra manual `F8`. Keeping only `held_invoice_id` cleanly tells Alpine both that Step 1 succeeded (`clearCart` + print slip if toggled) and avoids unused payload fields. |
| **AR-3** | **3-Tier Exception Hierarchy (`1.5`)** | Re-base `BusinessLogicException` on `\Exception` (not `\RuntimeException`) with `: static` LSB factories, `asConflict()`/`isConflict()`, `withContext()`/`context()`, `dontReport`, and `422` `RpcResponse` rendering. Leave `PurchaseInvoiceService` unmigrated in Step 1, then migrate it into `PurchaseInvoiceException`. | **Keeping `BusinessLogicException extends RuntimeException`:** Mixes expected localized domain rejections with infrastructure/PDO `RuntimeException`s so overly broad `catch (RuntimeException)` handlers risk swallowing DB/runtime failures or reporting domain rejections as 500s. **`self` in named factories:** Breaks LSB when subclasses inherit factories. **`final` exceptions:** Premature while subclasses may still expand. |
| **AR-4** | **Unified POS Runners (`InteractsWithPosExecution`) & Coverage-First Refactoring** | Extract `runPosAction()`, `runPosRpc()`, `hasActiveStore()`, `handleBusinessLogicException()`, and `logUnexpectedException()`, keeping `$permissions` and `$requireStore` centralized in both runners, while building `PosTerminalRunPosRpcTest`, `PosTerminalRunPosActionTest`, and `PosTerminalCoverageGapsTest` to lock behavior before reorganization. | **Leaving inline `try/catch`/permission/store boilerplate repeated across 14 POS entrypoints:** Caused drift (9 methods leaked raw `$e->getMessage()`, some skipped `report($e)` or context logging, and unused `failureTitle:` args littered non-notifying RPCs). |
| **AR-5** | **Filament `Page` Settings in Traits (`ComponentSettings`) & `getDefaultSlug()`** | Override Filament `Page` / `HasRoutes` getter methods (`getView()`, `getLayout()`, `getDefaultSlug()`, `getNavigationIcon()`, `getNavigationSort()`, plus label/title getters) inside `ComponentSettings`, and keep `SHORTCUTS` as a trait constant (PHP 8.3). | **Moving `$slug`, `$navigationIcon`, `$navigationSort`, `$view`, `$layout` properties into `ComponentSettings`:** PHP throws a `FatalError` (*"define the same property in the composition... definition differs"*) because `Filament\Pages\Page` / `HasRoutes` already declare those inherited properties with different initial defaults (`null` / `'filament-panels::...'` / uninitialized). **Overriding `getSlug()` directly instead of `getDefaultSlug()`:** Would bypass `HasRoutes::getSlug()`'s `PageConfiguration` suffixing (`$configuration->getSlug()` / `/{key}`), whereas overriding `getDefaultSlug()` preserves full configuration support. |
| **AR-6** | **Trait-Only `PosTerminal` Modularization (Evolved Option C + Domain Split)** | Split `PosTerminal.php` (~1,911 lines → 53-line shell) purely using PHP traits under `App\Filament\Concerns\PosTerminal\` with `@mixin PosTerminal`: preserving the user's `ComponentSettings`, `Authorization`, and `Validation` traits untouched, and organizing remaining members into `InteractsWithPosExecution`, `ManagesPosStoreAndCatalog`, `HandlesPosCheckoutAndDrafts`, `HandlesPosCashShifts`, and `HandlesPosSaleReturns`. | **Splitting modals into child Livewire components (Option 3):** Breaks reactive `$wire` coupling between Alpine and server state (`$wire.customerList`, `$wire.activeShift`, shortcuts `F2`–`F9`), adding network round-trips and state sync bugs (`rules-3.md`). **External service/validator classes right now (Option 2):** Deferred to avoid extra indirection and keep pure trait-only cohesion first. **Combining Shifts & Returns in `HandlesPosShiftsAndReturns`:** Replaced with separate `HandlesPosCashShifts` and `HandlesPosSaleReturns` traits because Cash Shifts and Sale Returns share different models, services, and permissions (`$backOfficeRequireOpenShift` in `Store` sync is their only surface overlap). |
| **AR-7** | **Transaction Statefulness & Guarded `ValidatesBeforeFinalizeConfirmation` Cleanup** | Use `try / finally` around `$this->shouldFinalize = true` in `ValidatesBeforeFinalizeConfirmation::runWithFinalize()` and always pass `onRollback` + `halt(true)` in `FinalizeActionRunner`. | **Removing `try / finally` and resetting `$this->shouldFinalize = false` inline after callback:** If validation or `Halt` throws before the end of the method, `$this->shouldFinalize` stays `true` for the rest of the Livewire lifecycle. Calling `$this->halt()` without `true` commits partial parent Filament transactions (`rules-1.md`). |
| **AR-8** | **Intentionally Omit `is_finite()` Guards vs. Reason & Active-Store Guards in `CashShiftService` (`2.1.1`–`2.1.3`)** | Intentionally drop `is_finite()` checks in `CashShiftService`, validate empty/whitespace `$reason` via `CashShiftException::invalidReason()`, and load `$store = Store::query()->active()->findOrFail($storeId)` in `openShift()` to pass `'company_id' => $store->company_id` explicitly. | **Adding `! is_finite()` guards across service methods:** Redundant defensive clutter because PHP `float` parameters reject `null` (`TypeError`) and Laravel's `numeric` / `decimal:0,2` rules + `json_decode` reject `INF`/`NAN` at the HTTP/Livewire boundary. **Using `\InvalidArgumentException` for blank `$reason`:** `CashShiftException::invalidReason()` keeps domain error contracts & bilingual EN/AR messaging uniform. **Relying solely on `BelongsToCompany::creating` for `company_id`:** Breaks headless queue/artisan callers (`auth()->hasUser() === false`), whereas reading `$store->company_id` from the required `Store::active()` query costs zero extra queries. |
| **AR-9** | **Skip `REPEATABLE READ` `sharedLock()` on `CashShiftService::getShiftBreakdown()` (`2.1.4`)** | Intentionally skip adding `sharedLock()` or forcing read transactions around `getShiftBreakdown()` (`summarizeSales()`, `summarizeCashMovements()`, `summarizeReturns()`). Keep locking strictly on `closeShift()`'s `$shift->lockForUpdate()`. | **Adding `sharedLock()` / locking all shift breakdown reads:** In `closeShift()`, `$shift->lockForUpdate()` already executes before `getShiftBreakdown()`, and no callers wrap `closeShift()` in a parent transaction today. Any minor read skew during standalone breakdown viewing is temporary (resolved on refresh) and does not cause lost updates or corrupted persisted close totals. Adding `sharedLock()` across summary queries adds lock contention for negligible gain until parent transactions are ever introduced. |
| **AR-10** | **`PosCheckoutService` Lock Ordering, Conflict Exceptions, Missing-Item Warning & DTO Image Cleanup (`2.2.1`, `2.2.2`, `2.2.4`, `2.2.5`)** | Order variants with `->orderBy('id')` and lock conditionally (`bool $lockVariants = true`, `false` from `holdCart()`); throw localized `DraftInvoiceUnavailableException` (`notFound` / `alreadySettled`) in `discardDraftInvoice()`; return missing-item warning counts from `getDraftInvoiceForRehydration()` with `Notification::warning()`; remove speculative `method_exists($product, 'getFirstMediaUrl')` check in `PosProductVariantDTO` (`image: null`). | **Locking variants during `holdCart()`:** Holds never decrement inventory, so `FOR UPDATE` locks needlessly block concurrent cashiers finalizing overlapping carts. **Dropping `alreadySettled` vs. `notFound` distinction on `discardDraftInvoice()`:** Using `->draft()->firstOrFail()` leaked `ModelNotFoundException` (generic 404/unexpected error) instead of explaining to cashiers whether a held draft was already paid/voided or missing. **Silently skipping null-variant draft lines or auto-deleting FK rows:** Soft-warning preserves existing item data while alerting the cashier to missing items. **Keeping dead `getFirstMediaUrl` DTO hook:** `Product` has no media trait today; Option A eliminates premature dead code until `product.media` eager-loading is formally added. |
