# POS Core Architecture & Code Review Audit

**Reviewed Files:**
- [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php)
- [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php)
- [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php)

**Coupled Context Verified:**
- [SaleInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php), [ProductVariant.php](file:///d:/Herd/markt_pos/app/Models/ProductVariant.php), [CashShift.php](file:///d:/Herd/markt_pos/app/Models/CashShift.php), [CashShiftException.php](file:///d:/Herd/markt_pos/app/Exceptions/CashShiftException.php), [CashShiftsTable.php](file:///d:/Herd/markt_pos/app/Filament/Resources/CashShifts/Tables/CashShiftsTable.php), [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php), [sale_invoice_pos_rules.md](file:///d:/Herd/markt_pos/.z/sale_invoice_pos_rules.md), and cash shift migrations.

> [!NOTE]
> Overall, the core architecture is strong: transaction boundaries are mostly clean, blind cash counts are properly enforced server-side (`canViewShiftSummary`), `open_lock` DB uniqueness is cleanly modeled, and Laravel Octane safety is respected (stateless services). Below are the concrete bugs, uncovered edge cases, logging blind spots, and engineering trade-offs identified.

---

## 1. Critical Bugs (Financial, Concurrency, & Security)

### 1.1 Wholesale-Disabled Variant Can Be Checked Out for \$0.00 (Financial Hole)
- **Where:** [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L692), [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L205-L229), and [SaleInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php#L144-L162)
- **Bug:** Neither `validateCheckoutPayload()`, `saveDraftInvoice()`, nor `SaleInvoiceService::processLineItems()` verifies `$variant->wholesale_enabled` when `price_type === PriceType::Wholesale`.
  - In [ProductVariant.php](file:///d:/Herd/markt_pos/app/Models/ProductVariant.php#L116-L153), `hasWholesaleQtyThreshold()` returns `false` when `wholesale_enabled = false`, `getBasePrice(Wholesale)` returns `(float) $this->wholesale_price` (`0.0` when disabled/null), and `getMinimumAllowedPrice(Wholesale)` also returns `0.0`.
- **Impact:** A tampered POS request—or a held draft resumed after a manager disables wholesale on a variant—can sell the item at **\$0.00**.
- **Fix:** Enforce `$variant->wholesale_enabled` authoritatively in `SaleInvoiceService::processLineItems()` (and/or `PosCheckoutService::saveDraftInvoice()`), throwing a localized domain exception.

### 1.2 Duplicate `variant_id` Lines Bypass Stock Validation in `saveDraftInvoice()`
- **Where:** [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L195-L216) and [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L690)
- **Bug:** `saveDraftInvoice()` checks `$quantity > (float) $variant->quantity` **per line** without accumulating quantities across duplicate `variant_id` entries, and `validateCheckoutPayload()` has no `distinct` rule on `cart.*.variant_id`.
- **Impact:** If two lines reference the same variant (stock = 5, line 1 qty = 4, line 2 qty = 4):
  - `holdCart()` **succeeds** and persists an impossible 8-unit draft.
  - `checkout()` passes `saveDraftInvoice()`, deducts line 1 in `SaleInvoiceService::finalize()`, and then crashes mid-loop on line 2 with `InsufficientStockException` (which is not a `BusinessLogicException`, so it lands in `catch (Throwable)` and logs a fake server crash).
- **Fix:** Enforce `distinct` on `cart.*.variant_id` if POS carts guarantee one line per variant, AND/OR accumulate requested quantities per `variant_id` in `saveDraftInvoice()` before checking against `(float) $variant->quantity`.

### 1.3 `openShift()` Race Condition Leaks Raw SQL `UniqueConstraintViolationException`
- **Where:** [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L87-L101)
- **Bug:** `openShift()` performs a non-locking `->exists()` check before `CashShift::create(...)`. If two concurrent requests (double-click across tabs/retry) run simultaneously, both pass `exists()` and the second hits the `cash_shifts_open_lock_unique` constraint, throwing `UniqueConstraintViolationException`.
- **Impact:** Because it is not caught and translated into `CashShiftException::alreadyHasOpenShift()`, `PosTerminal::openCashShift()` catches it as `Throwable`, logs an error, and leaks the raw MySQL `1062 Duplicate entry` message to the cashier modal.
- **Fix:** Catch `UniqueConstraintViolationException` around the `DB::transaction(...)` (outside the transaction block so rollback/savepoint state stays clean) and rethrow `CashShiftException::alreadyHasOpenShift()` when the open-lock constraint is violated (verified via `activeShiftQuery()->exists()`).

### 1.4 `holdAndResumeDraft()` Is Not Atomic — Creates Orphan Held Carts & Leaves Stale Active Cart
- **Where:** [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L595-L665) and [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php#L3485-L3496)
- **Bug:** Despite the docblock claiming *"Atomically hold the active POS cart and fetch the selected draft"*, `holdCart()` runs and commits **first**, sends a green success toast, and *then* `getDraftInvoiceForRehydration($resumeDraftId)` runs outside any transaction.
- **Impact:** If `$resumeDraftId` was finalized or discarded by another register a second earlier:
  1. The cashier's current cart is already committed to the DB as a new draft + green toast fired.
  2. `getDraftInvoiceForRehydration()` throws `DraftInvoiceUnavailableException` → red toast fired + returns `RpcResponse::error(...)`.
  3. Alpine sees `!response.success` and returns **without clearing or updating `resumedInvoiceId` on the active cart**—so the cashier still has the exact same items in their cart while a duplicate draft now sits in the database.
- **Fix:** Move `holdAndResumeDraft()` orchestration into `PosCheckoutService` inside a single `DB::transaction()` that locks/validates the target `$resumeDraftId` is still an available draft **before** committing the hold, and only send the success toast after the transaction commits.

### 1.5 Raw Exception Messages (`$e->getMessage()`) Exposed Directly to Users Across `PosTerminal`
- **Where:** [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L279), [#L433](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L433), [#L550](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L550), [#L660-L663](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L660-L663), [#L810](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L810), [#L883](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L883), [#L967-L970](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L967-L970), [#L1019-L1022](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1019-L1022), [#L1073-L1076](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1073-L1076), [#L1130](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1130), [#L1195](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1195), [#L1272](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1272), [#L1354](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1354)
- **Bug:** Every `catch (Throwable $e)` returns `$e->getMessage()` directly to toasts or `RpcResponse::error()`.
- **Impact:** Any `QueryException`, PDO deadlock, `TypeError`, or `ModelNotFoundException` leaks raw SQL, schema names, or English PHP internals to cashiers (even in Arabic UI).
- **Root Cause & Fix:** Right now, `SaleInvoiceService` throws raw `\RuntimeException` and `InsufficientStockException` extends `\RuntimeException` rather than `BusinessLogicException`, forcing `PosTerminal` to print `$e->getMessage()` in `catch (Throwable)`.
  - Make `InsufficientStockException` and `SaleInvoiceService` business-rule violations inherit from `BusinessLogicException` (safe, localized user-facing messages).
  - In `catch (Throwable $e)`, always return `__('pos.unexpected_error')` (with optional debug-only details locally) instead of raw `$e->getMessage()`.

### 1.6 Missing `#[Locked]` on Server-Owned Livewire Properties (DoS via `$perPage`)
- **Where:** [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L66-L101)
- **Bug:** Only `$storeId` is `#[Locked]`. `$perPage`, `$minBarcodeSearchLength`, `$requireOpenShift`, `$activeShift`, `$activeShiftMovements`, `$storeList`, `$customerList`, `$heldCartsCount`, etc. are unlocked public Livewire properties.
- **Impact:** A client can call `$wire.set('perPage', 1000000)` to trigger a heavy query DoS, or mutate server-derived UI state (`$activeShift`, `$requireOpenShift`, `$currencySymbol`). Also, `public bool $isProcessing = false` (line 66) is unused dead code on the PHP side.
- **Fix:** Add `#[Locked]` to all server-owned properties (everything except `$search` and `$categoryId`) and remove unused `$isProcessing`.

---

## 2. High-Impact Edge Cases, Validation Gaps & Side Effects

### 2.1 [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php)
1. **\$0.00 Movement Allowed via Sub-Cent Input:**
   - [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L112-L117) checks `if ($amount <= 0)` *before* `$roundedAmount = round($amount, 2)`. Passing `0.004` passes both Laravel's `gt:0` rule and `$amount <= 0`, inserting a **\$0.00** `CashMovement`.
   - **Fix:** Validate `if (! is_finite($amount) || $roundedAmount <= 0)` *after* rounding in `recordMovement()` (and `is_finite` in `openShift`/`closeShift`), and add `'decimal:0,2'` (plus `'min:0.01'` for movement amount) in `PosTerminal` validators so scientific notation (`1e5`) and 3+ decimal inputs are rejected cleanly.
2. **Whitespace-Only `$reason` Saved Directly via Service:**
   - [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L116): `$cleanReason = trim($reason)` is never checked for emptiness; direct service callers (back-office actions, APIs, tests) can persist `reason = ''`.
3. **Implicit `company_id` Reliance on `auth()` in `openShift()`:**
   - [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L92-L100) omits `'company_id'`, relying on `BelongsToCompany`'s `creating` hook. Calling `openShift()` from a queue/CLI/test without `auth()` fails with a `NOT NULL` SQL error, and `openShift()` never verifies the store exists/is active. Resolving `$store = Store::query()->active()->findOrFail($storeId)` and passing `'company_id' => $store->company_id` decouples the service from `auth()` and enforces store validity.
4. **InnoDB `REPEATABLE READ` Snapshot Nuance in `closeShift()` → `getShiftBreakdown()`:**
   - [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L271-L283): If `closeShift()` is ever invoked inside an outer transaction that already performed a non-locking `SELECT`, `getShiftBreakdown()`'s non-locking aggregate queries read a stale MVCC snapshot and can miss a concurrent checkout that committed right before `lockForUpdate()` acquired the shift row. Passing a `bool $useCurrentRead = false` (`->sharedLock()` / `->lockForUpdate()` when called from `closeShift()`) guarantees a current read in InnoDB.
5. **Silent Monetary Drop When New `PaymentMethod` or `CashMovementType` Cases Are Added:**
   - [CashShiftService.php](file:///d:/Herd/markt_pos/app/Services/CashShiftService.php#L174-L218): `$salesByMethod` and `$movementsByType` hardcode the 4 current enum values. If a 5th payment method (e.g., `Split`) or movement type is added later, `invoices_count` / `movements_count` will increment while its monetary amount is **silently ignored**, breaking reconciliation totals without any error or log.
   - **Fix:** Derive direction/aggregation dynamically via `$type->isInflow()` / enum cases, and log a `Log::warning` if an unknown DB enum value is encountered.
6. **Dead Code:** [CashShiftException::storeMismatch()](file:///d:/Herd/markt_pos/app/Exceptions/CashShiftException.php#L47-L53) is defined and translated (`cash_shift.shift_store_mismatch`) but never thrown anywhere.

### 2.2 [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php)
1. **Deadlock Risk, Unnecessary Locking, Active-Flag Gap & Lazy Load in `saveDraftInvoice()`:**
   - [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L188-L193): `ProductVariant::whereIn('id', $variantIds)->filterByStore($storeId)->lockForUpdate()->get()` lacks `->orderBy('id')` (risk of InnoDB lock-order deadlocks when two cashiers scan the same items in opposite order if the `store_id` index is chosen).
   - It also acquires `lockForUpdate()` on `product_variants` during **`holdCart()`**, which never modifies stock—creating unnecessary lock contention against active checkouts. Pass `bool $lockVariants = true` (`true` for `checkout()`, `false` for `holdCart()`).
   - It does **not** filter `->active()` on `ProductVariant` (or parent `Product`), allowing deactivated products/variants sitting in a held draft to be checked out.
   - It does **not** eager-load `product`, so on insufficient stock (line 211), `$variant->full_qualified_name` triggers a lazy load (will throw `LazyLoadingViolationException` if strict lazy loading is enabled).
2. **`discardDraftInvoice()` Throws Raw `ModelNotFoundException`:**
   - [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L440-L445) uses `->draft()->firstOrFail()`, whereas `saveDraftInvoice()` and `getDraftInvoiceForRehydration()` throw localized `DraftInvoiceUnavailableException` (`notFound` / `alreadySettled`). If two registers race to discard/settle the same held cart, the cashier sees raw `"No query results for model [App\Models\SaleInvoice]."` and a noisy `Log::error`.
3. **Implicit `auth()` Coupling:**
   - [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L67) casts `auth()->id()` to `(int)` (`0` if unauthenticated) and line [183](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L183) accesses `$user->id` without null-checking. Accepting `?int $userId = null` (defaulting to `Auth::id()` with an explicit guard) matches `CashShiftService` and `SaleInvoiceService::finalizeReturn()`.
4. **Silently Dropped Missing Variants on Draft Rehydration:**
   - [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L361-L365) silently `continue`s if `$item->variant` is null (deleted/inaccessible), with no warning flag returned to the cashier.
5. **Forward N+1 Trap on Product Images:**
   - [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php#L381) and [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L318) check `method_exists($variant->product, 'getFirstMediaUrl')`. `Product` does not currently use `InteractsWithMedia`, so it is safe today—but the moment media is added to `Product`, both queries will immediately incur an N+1 query unless `'product.media'` is eager-loaded.

### 2.3 [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php) (+ Alpine Interaction Side Effects)
1. **Duplicate Customer & Shipping Destination Entries After Quick-Create:**
   - [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L795) and [#L868](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L868) append `$result` to `$this->shippingDestinationList[]` and `$this->customerList[]`.
   - Meanwhile, [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php#L2659) and [#L3078](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php#L3078) **also** call `this.customers.push(created)` and `this.shippingDestinations.push(created)` on the same `$wire` array getter—duplicating the newly created item twice in the dropdown.
2. **Stale `$this->requireOpenShift` After Store Setting Changes:**
   - [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1471-L1519): `refreshActiveShiftState()` refreshes `$this->activeShift` and `$this->activeShiftMovements`, but **never refreshes `$this->requireOpenShift`**. If a manager toggles `require_open_shift` on while a cashier's POS tab is open, checkout fails with `CashShiftException::openShiftRequired()`, `refreshActiveShiftState()` runs, yet the UI still believes `$this->requireOpenShift === false` and hides the closed-register banner/button.
3. **Store Switch (`changeStore`) Leaves Stale Filters & Presets:**
   - [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L245-L268) does not reset `$this->categoryId = null` or `$this->search = ''`. Switching from Store A (with a Store A category selected) to Store B shows an empty product grid.
   - In [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php#L137), `clearCart()` runs synchronously *before* `$wire.changeStore()` succeeds, and `this.extraItemPresets` is never cleared when switching stores (so Store A's presets bleed into Store B).
   - Also, `stores()`, `changeStore()`, and `resolvePersistedStoreId()` do not filter `Store::query()->active()`, allowing deactivated stores in the switcher.
4. **Validation Gaps in `validateCheckoutPayload()` & `createShippingDestination()`:**
   - [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L693-L721):
     - No `max:100` when `discount_type === 'percentage'` (for `cart.*.discount_amount`, this causes `CartItemDTO::fromArray()` to throw an untranslated `InvalidArgumentException` logged as a server error; for `meta.global_discount_amount`, it bypasses RULE G-1 in [sale_invoice_pos_rules.md](file:///d:/Herd/markt_pos/.z/sale_invoice_pos_rules.md#L308-L313) and persists `discount_amount = 150` while silently capping at 100%).
     - `meta.extra_items.*.amount` uses `'min:0'` instead of `'gt:0'` (contradicting [sale_invoice_pos_rules.md](file:///d:/Herd/markt_pos/.z/sale_invoice_pos_rules.md#L371) and the Alpine UI).
     - Missing upper bounds (`max:999999999.99`) on checkout monetary amounts and `createShippingDestination` `cost`, allowing `SQLSTATE[22003]` numeric overflow crashes.
     - `meta.draft_invoice_id` checks `Rule::exists('sale_invoices', 'id')->where('company_id', $companyId)` without `->where('store_id', $storeId)`, AND catching missing drafts at `Rule::exists` produces a different toast title/UX (`Checkout Failed`) than settled drafts caught by `DraftInvoiceUnavailableException` (`Draft Invoice Unavailable` + F4 hint).
5. **UX Copy & Double-Error Glitches:**
   - [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1239): When `recordCashMovement()` finds no open shift, it returns `__('cash_shift.open_shift_required')` (*"...before completing checkout"*), which is misleading when recording a drawer movement.
   - [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L506): Updating an existing held draft still displays `"Draft invoice #X created"`.
   - Unauthorized RPC calls (`openCashShift`, `recordCashMovement`, `closeCashShift`, `createCustomer`, `createShippingDestination`) send a Filament danger toast inside `authorizeAction()` **and** return `RpcResponse::error(...)`, which `RpcHandler.handle()` displays a second time in the modal banner.
   - `paginatedVariants()` ([line 1580](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1580-L1614)) checks `ProductVariant::active()` but not parent `Product::active()`; barcode fast-path skips inactive check before `limit(100)` and cannot match alphanumeric barcodes (e.g., Code-128 / SKU barcodes) because of `ctype_digit($term)`.
6. **Livewire Scaling Bottleneck (`$customerList`):**
   - [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L83), [#L1555-L1560](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1555-L1560): Loads **all** active customers into a public Livewire property with no limit. Livewire serializes and round-trips every public property on every interaction (product search, pagination, shift action). Once a tenant reaches thousands of customers, every POS click will serialize megabytes of JSON. (Plan for async customer search RPC as tenants grow.)
7. **SuperAdmin Defensive Guard:**
   - [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L148) allows a `SuperAdmin` with `company_id = null`, which would immediately crash on line [1447](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L1447) (`$this->user->company->currency_symbol`). Requiring `filled($user->company_id)` unconditionally matches [sale_invoice_pos_rules.md](file:///d:/Herd/markt_pos/.z/sale_invoice_pos_rules.md#L583-L584).

---

## 3. Error Logging & Observability Audit ("Ghost Errors")

> [!WARNING]
> Because every public method in `PosTerminal` wraps execution in `try { ... } catch (Throwable $e)` and returns gracefully (never rethrowing), **Laravel's global exception handler (`bootstrap/app.php`) NEVER sees these exceptions**. Telescope's Exceptions tab, Sentry/Flare, and global reporters are blind unless `report($e)` is explicitly invoked alongside structured logging.

### Specific Logging Gaps Found:
1. **No `report($e)` on Unexpected Failures:** Calling `Log::error(...)` writes to the log file, but bypasses Laravel's exception reporting pipeline (`report($e)`). Calling `report($e)` alongside structured `Log::error(...)` guarantees both log traceability and APM/tracker visibility.
2. **Missing Multi-Tenant & Entity Context in Logs:**
   - `processCheckout` ([L428](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L428)), `holdCart` ([L545](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L545)), and `holdAndResumeDraft` ([L655](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L655)) log **only `error` and `trace`**—missing `company_id`, `store_id`, `user_id`, `draft_invoice_id`, `payment_method`, `cart_count`, and `exception_class`.
   - `changeStore`, `createShippingDestination`, `getExtraItemPresets`, `getHeldInvoices`, `fetchDraftInvoice`, `discardDraftInvoice`, and `getLocalizedCartLabels` omit `company_id`, `user_id`, and `exception_class`.
   - `openCashShift`, `recordCashMovement`, and `closeCashShift` omit `company_id`, `shift_id`, and `exception_class`.
3. **False-Positive `Log::error` Noise:**
   - [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L374), [#L490](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L490), [#L607](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php#L607) throw raw `new Exception(__('pos.select_store_first'))` inside `try`, causing a normal UI guard to be logged as a full `Log::error` crash with stack trace.
4. **Silent Conflict / Concurrency Events (Zero Trace):**
   - `BusinessLogicException` catches log nothing. Normal validation rejections shouldn't spam `error` logs, **but** concurrency/race conflicts (`DraftInvoiceUnavailableException::alreadySettled()`, `CashShiftException::alreadyHasOpenShift()`, `CashShiftException::cannotModifyClosedShift()`, `CashShiftException::shiftAlreadyClosed()`) should log at `Log::warning(...)` with `company_id`, `store_id`, `user_id`, and `shift_id`/`invoice_id` so support has an audit trail.
5. **100% Ghost Error in Force Close (Related Caller):**
   - In [CashShiftsTable.php](file:///d:/Herd/markt_pos/app/Filament/Resources/CashShifts/Tables/CashShiftsTable.php#L337-L345), `catch (Throwable $e)` converts the error into a Filament `Halt` exception with **zero logging**—if a force-close fails due to a DB error, there is no trace anywhere in the logs.
6. **No Deadlock Retry (`attempts: 3`) on Contended Transactions:**
   - `PosCheckoutService::checkout()` and `CashShiftService::closeShift()` use `DB::transaction(fn () => ...)` with default `attempts = 1`. Under busy multi-register POS traffic, transient InnoDB deadlocks fail immediately instead of retrying cleanly (`DB::transaction(..., 3)`).

---

## 4. Architecture & Engineering Balance (Over / Under-Engineering Check)

- **Not over-engineered:** `CashShiftService` and `PosCheckoutService` are right-sized, readable, stateless, and free of unnecessary abstractions (no pointless repositories/interfaces). Keep them that way.
- **Where `PosTerminal.php` is under-refactored (1,634 lines):**
  1. **Copy-pasted orchestration** across `processCheckout()`, `holdCart()`, and `holdAndResumeDraft()` (~180 lines of repeated guard/validation/DTO/error handling).
  2. **Copy-pasted string sanitization** (`array_map(fn ($v) => is_string($v) ? ...)` repeated 5 times) → extract a single private `sanitizeValidatedInput(array $validated): array` helper.
  3. **Copy-pasted error logging & response formatting** across 13 `catch (Throwable)` blocks → extract a single private `logUnexpectedException(string $action, Throwable $e, array $context = []): void` helper that always attaches `company_id`, `store_id`, `user_id`, `exception_class`, and calls `report($e)` + `Log::error(...)`.
  4. **Cohesive modularization (optional, pragmatic):** Splitting `PosTerminal.php`'s 4 domains into 2–3 Livewire traits (e.g., `InteractsWithCashShifts`, `InteractsWithHeldCarts`) keeps the class navigable without breaking Livewire state or over-engineering.
  5. **Minor SRP leak:** `createCustomer()` and `createShippingDestination()` execute `DB::transaction()` + `Model::create()` directly in `PosTerminal`. They are tiny (6 lines each), so extracting full service classes right now would be over-engineering unless they gain real business logic later.

---

## 5. Suggested Remediation Roadmap

### Batch 1 — Critical Correctness & Security (Must-Fix)
- [ ] Block wholesale checkout when `wholesale_enabled = false` in `SaleInvoiceService` / `PosCheckoutService`.
- [ ] Fix duplicate `variant_id` cumulative stock validation & deterministic `orderBy('id')` locking (+ skip variant lock on `holdCart`, filter `->active()`, eager-load `product`).
- [ ] Handle `UniqueConstraintViolationException` in `CashShiftService::openShift()`, add post-rounding `<= 0` & empty-reason guards, and resolve `company_id` from `Store`.
- [ ] Make `holdAndResumeDraft()` truly atomic inside `PosCheckoutService`.
- [ ] Stop leaking raw `$e->getMessage()` in `catch (Throwable)` by unifying domain exceptions (`InsufficientStockException`, `SaleInvoiceService` business rules) under `BusinessLogicException`.
- [ ] Add `#[Locked]` to server-owned Livewire properties, remove dead `$isProcessing`, and fix duplicate customer/destination push in [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php).

### Batch 2 — Logging, Observability & Edge-Case Hardening
- [ ] Centralize structured `logUnexpectedException()` (`company_id`, `store_id`, `user_id`, `exception_class` + `report($e)`), add `Log::warning` on concurrency conflicts, and fix the ghost error in [CashShiftsTable.php](file:///d:/Herd/markt_pos/app/Filament/Resources/CashShifts/Tables/CashShiftsTable.php#L337-L345).
- [ ] Update `discardDraftInvoice()` to throw localized `DraftInvoiceUnavailableException`.
- [ ] Refresh `$this->requireOpenShift` inside `refreshActiveShiftState()`, reset filters/presets on `changeStore()`, filter `Store::active()`, fix percentage `max:100`, `extra_items.amount` `gt:0`, `decimal:0,2`, and UX copy mismatches.
- [ ] Add `DB::transaction(..., 3)` for deadlock retry & current-read locking in `closeShift()` breakdown, plus dynamic enum aggregation in `getShiftBreakdown()`.

### Batch 3 — Cleanup & Comprehensive PHPUnit Coverage
- [ ] Deduplicate checkout/hold/sanitization helpers in [PosTerminal.php](file:///d:/Herd/markt_pos/app/Filament/Pages/PosTerminal.php).
- [ ] Add comprehensive PHPUnit tests covering every edge case above (wholesale disabled, duplicate variant IDs, concurrent `openShift`, atomic `holdAndResumeDraft`, sub-cent movements, `discardDraftInvoice` race, raw error sanitization, etc.).
