
## 10. Out of Scope for v1.0

The following will be planned for **v2.0 and beyond**:

Feature                                      
-------------------------------------------
- Export invoices to Excel
- Add explicit backing-value enums assertions as a lightweight contract guard.
- Review and enforce permissions for each role and each action
- Loyalty points program                     
- Online ordering / delivery                 
- Mobile app                                 
- Card terminal integration (HyperPay, etc.) 
- Automated subscription billing             
- Self-checkout kiosk                        
- AI demand forecasting                      
- E-commerce integration                     
- HR / Payroll                               
- ERP integration                            
- Offline support                            
- other countries except Egypt               
- Performance & Database Optimization
  - **Optimize `max_returnable` Calculation in Returns (N+1 Prevention):**
        - In `SaleReturnInvoiceForm`, the `max_returnable` is currently calculated dynamically by querying the database for the original `SaleInvoiceItem` inside a repeater loop, causing N+1 queries.
        - **Solution:** Instead of saving `max_returnable` to the database (which risks stale data and race conditions if multiple returns are made), implement a static array cache inside the form to eager-load and store the original items in memory during request execution
  - **Optimize Per-Item `SUM(quantity)` Returnable Quantity N+1 Queries on Return Forms (`SaleReturnInvoiceForm` & `PurchaseReturnForm`):**
        - **Deferred Decision (from F.5 review):** Normal v1 invoices usually have <= 50–100 items, returns happen less frequently than POS sales, and current live `SUM` queries are 100% financially accurate and battle-tested. Keep Return form `product_search` unlimited (scoped by `original_invoice_id`) and defer this N+1 optimization to v2.0+ so v1 ships fast and safely.
        - **Files Affected:** `app/Models/SaleInvoiceItem.php` (`L81-L110`), `app/Models/PurchaseInvoiceItem.php` (`L110-L146`), `app/Filament/Resources/SaleReturnInvoices/Schemas/SaleReturnInvoiceForm.php`, `app/Filament/Resources/PurchaseReturns/Schemas/PurchaseReturnForm.php`.
        - **What is happening today (in simple language):**
          - Suppose an original invoice has **50 items**, and the user opens a Sale Return or Purchase Return for that invoice.
          - For every single item, the Return form needs to show **`Max: X`** (*how many units are still left to return*).
          - The original line already knows its sold/purchased `quantity` (e.g., `10`), **but** to find how many units were already returned in previous finalized returns, `getFinalizedReturnedQuantity()` runs a **brand-new SQL query for that single row**:
            ```sql
            SELECT SUM(quantity)
            FROM sale_return_invoice_items
            WHERE original_item_id = ?
              AND EXISTS (SELECT 1 FROM sale_return_invoices WHERE id = sale_return_invoice_id AND status = 'finalized')
            ```
          - Because nothing preloads those sums in bulk:
            1. Loading `product_search` `options()` (and re-evaluating it on Livewire updates) on a 50-item invoice runs **1 query + 50 separate `SUM` queries (51 queries)**.
            2. Searching in `product_search` (`getSearchResultsUsing()`) runs 1 `SUM` query per matched item.
            3. Clicking **"Return All Remaining Items"** (`getAllInvoiceItemsForReturn()`) loops over all 50 items and also fires **50 separate `SUM` queries**.
        - **Options Evaluated:**
          - **Option A — Store a cached `returned_quantity` column on `sale_invoice_items` / `purchase_invoice_items` *(Rejected — Over-Engineered)*:**
            - Requires migrations and keeping a denormalized counter synced across every finalize, cancel, and reversal path. Any missed path causes silent financial/return drift.
          - **Option B — Ad-hoc `GROUP BY` `SUM` map inside Filament Form closures *(Rejected — Fragile & Duplicated)*:**
            - Duplicates the `"where finalized return"` business rule inside UI forms, forces passing `$returnedMap` arrays into formatting helpers, and leaves `getAllInvoiceItemsForReturn()` unoptimized.
          - **Option C — Laravel-Native `withFinalizedReturnedQuantity()` Scope + Automatic Reuse *(Recommended — Clean, Realistic, Maintainable)*:**
            - Let Eloquent load all item sums in **the exact same 1 SQL query** using Laravel's native `withSum()`, and teach `getFinalizedReturnedQuantity()` to automatically read that preloaded attribute when present.
            - **Why it is safe & fast:**
              - **Existing DB indexes already cover it:** `sale_return_invoice_items.original_item_id`, `sale_return_invoice_items.sale_return_invoice_id`, `purchase_return_items.original_item_id`, and `purchase_return_items.purchase_return_id` are all already FK-indexed in MySQL (**zero migrations required**).
              - **Global scopes match 100%:** `SaleReturnInvoice` and `PurchaseReturn` both use `BelongsToCompany` + `BelongsToStore`, and `withSum()` uses the exact same `whereHas(...)->finalized()` constraint as the existing live query.
              - **Zero drift / 100% live accuracy during Finalization:** `SaleInvoiceService` and `PurchaseInvoiceService` lock and query inside `DB::transaction()` **without** the UI scope, so finalization always runs the live `SUM` query under locks.
              - **Zero breaking changes:** Any caller that does not apply the scope, or passes `$excludeReturnItemId !== null`, transparently falls back to the existing live SQL query.
              - **Clean SQL `NULL` handling:** When an item has zero returns, MySQL `withSum()` sets the attribute to `null` in `$this->attributes`. Checking `array_key_exists(self::FINALIZED_RETURNED_QUANTITY_SUM, $this->attributes)` catches `null` and returns `0.0` without triggering a fallback query.
        - **Code Design & 4 Concrete Refinements Caught During Skeptical Audit:**
          1. **Model Constant + Scope + Smart Reuse (`SaleInvoiceItem` & `PurchaseInvoiceItem`):**
             - **Refinement #1 (No magic alias string):** Define `private const string FINALIZED_RETURNED_QUANTITY_SUM = 'finalized_returned_quantity_sum';` on both models so the `withSum()` alias and `array_key_exists(...)` check can never silently drift out of sync due to a typo.
             - **Refinement #2 (Document in-memory staleness & transaction boundary clearly in PHPDoc):** Explicitly document on both `withFinalizedReturnedQuantity()` and `getFinalizedReturnedQuantity()` that:
               - The scope is for **read-only UI / listing queries** (`product_search`, `Return All`).
               - It **must NOT** be applied inside write/finalization transactions where live locked sums are required.
               - If an in-memory preloaded model is reused after mutating returns in the same request, call `$item->refresh()` to wipe the preloaded attribute (which reloads `SELECT *` and restores live queries).
               - Passing `$excludeReturnItemId !== null` automatically bypasses the preloaded attribute and executes a live query.
             - **Refinement #3 (Fractional UOM float-drift safeguard):** Wrap `getInvoiceReturnableQuantity()` subtraction with `round(max(0.0, (float) $this->quantity - $returned), 3)` so 3-decimal UOM quantities (e.g., `0.300 - 0.100 - 0.200`) never leave IEEE-754 ghost remainders like `2.77e-17`.
             ```php
             private const string FINALIZED_RETURNED_QUANTITY_SUM = 'finalized_returned_quantity_sum';
             #[Scope]
             protected function withFinalizedReturnedQuantity(Builder $query): Builder
             {
                 return $query->withSum(
                     [
                         'returnItems as '.self::FINALIZED_RETURNED_QUANTITY_SUM => static fn (Builder $q) => $q->whereHas(
                             'saleReturnInvoice', // 'purchaseReturn' on PurchaseInvoiceItem
                             static fn (Builder $returnQuery) => $returnQuery->finalized()
                         ),
                     ],
                     'quantity'
                 );
             }
             public function getFinalizedReturnedQuantity(?int $excludeReturnItemId = null): float
             {
                 if ($excludeReturnItemId === null && array_key_exists(self::FINALIZED_RETURNED_QUANTITY_SUM, $this->attributes)) {
                     return (float) ($this->attributes[self::FINALIZED_RETURNED_QUANTITY_SUM] ?? 0);
                 }
                 $query = $this->returnItems()
                     ->whereHas('saleReturnInvoice', fn ($q) => $q->finalized());
                 if ($excludeReturnItemId) {
                     $query->where('id', '!=', $excludeReturnItemId);
                 }
                 return (float) $query->sum('quantity');
             }
             ```
          2. **Refinement #4 (Prevent Hidden N+1 Inside `getAllInvoiceItemsForReturn()` → `calculateRefundBreakdown()`):**
             - Both `SaleInvoiceService::calculateRefundBreakdown(SaleInvoiceItem $originalItem)` (`L368-L382`) and `PurchaseInvoiceService::calculateRefundBreakdown(PurchaseInvoiceItem $originalItem)` (`L227-L241`) access `$originalItem->invoice` and call `$originalInvoice->loadMissing('items')` inside the loop.
             - If `getAllInvoiceItemsForReturn()` fetches items separately without linking the parent relation, `calculateRefundBreakdown()` lazy-loads `$originalItem->invoice` once per row (turning one N+1 into another).
             - **Fix:**
               - Add a shared `protected static function originalInvoiceItemsQuery(int|string $invoiceId): Builder` helper on both `SaleReturnInvoiceForm` and `PurchaseReturnForm` applying `with(['variant.product', 'variant.barcodes'])->withFinalizedReturnedQuantity()->where('<fk>', $invoiceId)`, reused by `options()`, `getSearchResultsUsing()`, and `addScannedVariantToReturn()`.
               - Inside `getAllInvoiceItemsForReturn(SaleInvoice|PurchaseInvoice $invoice)`: load items via `$invoice->load(['items' => static fn ($q) => $q->with(['variant.product', 'variant.barcodes'])->withFinalizedReturnedQuantity()])` **and** bind `$originalItem->setRelation('invoice', $invoice)` on each item before calling `calculateRefundBreakdown($originalItem)`.
        - **Verification Checklist for v2.0 Implementation:**
          1. Add `FINALIZED_RETURNED_QUANTITY_SUM`, `#[Scope] withFinalizedReturnedQuantity()`, documented reuse in `getFinalizedReturnedQuantity()`, and `round(..., 3)` in `getInvoiceReturnableQuantity()` on both `SaleInvoiceItem` and `PurchaseInvoiceItem`.
          2. Add `originalInvoiceItemsQuery()` and wire `withFinalizedReturnedQuantity()` + `setRelation('invoice', $invoice)` into `SaleReturnInvoiceForm` and `PurchaseReturnForm`.
          3. Write PHPUnit tests proving:
             - Exact parity between preloaded (`withFinalizedReturnedQuantity()`) and live `getFinalizedReturnedQuantity()` across: zero returns (SQL `NULL` -> `0.0`), partial returns, multiple finalized returns summed together, draft returns ignored, fractional 3-decimal returns (`0.300 - 0.100 - 0.200 === 0.0`), `$excludeReturnItemId` live fallback, and `$item->refresh()` clearing the preloaded attribute.
             - Constant SQL query count (no N+1) across a multi-item invoice when rendering `product_search` options and calling `getAllInvoiceItemsForReturn()`.
          4. Run `vendor/bin/pint --dirty --format agent` and all related PHPUnit suites.

- Non-Inventory / Service Products
      - Add support for service-based businesses by allowing the creation of non-inventory products or service products (e.g., labor fees, repair fees, delivery services).
      - These items will bypass inventory deduction logic in the `InventoryService` while still acting as standard invoice line items with proper taxation and pricing support.

- Advanced Barcode Parsing (Weighted Items)
      In the Arab region (and globally), deli counters and butchers use scales that print a specific barcode (e.g., starts with 20 or 21, followed by the PLU code, then the weight/price). While your plan says "We do not need to support complex scale-generated barcodes", adding a smart barcode parser that automatically extracts weight and calculates price at the POS screen is a massive selling point for a premium supermarket POS.

- **Standardized Currency Codes (Native Money Formatting):** Migrate `currency_symbol` across the application to a standard ISO 4217 `currency_code` (e.g., USD, EGP, EUR). Update Company Settings to use a predefined list of codes rather than free text symbols. This will allow the application to fully utilize Filament's native `->money()` field and PHP's `NumberFormatter` for automatic locale-aware symbol formatting across the entire app.

- [ ] Real-Time: Instant Alerts (Zero Polling):
      You recently updated the polling to 60s. In a high-traffic supermarket, 60 seconds might be too long for a critical stock alert.
      Suggestion: Use Laravel Reverb (WebSockets). Instead of the browser "asking" if there are new alerts every minute, the server "pushes" them instantly. This makes the app feel alive and responsive.

- [ ] **Edit Finalized Invoices (Non-Financial Data):**
      - Allow authorized users to edit non-financial and non-inventory data on finalized invoices (Purchase, Sale, and Returns) without needing to process a refund or alter quantities.
      - Editable fields may include notes, customer, shipping destination, shipping cost, and vendor.
      - **Security:** This feature MUST be protected by custom granular permissions so the admin can strictly control which users are allowed to make these post-finalization changes.
      - **Audit Trail:** Any change made to an already finalized invoice (even if non-financial) must be immutably logged in the `finalized_invoices_audit_logs` table with a clear description of what was modified.
      - **Financial Consistency:** If a financial field like `shipping_cost` is edited, the system MUST trigger `recalculateTotals()` on the invoice so that `total_amount` stays consistent with the updated data.

- [ ] Smart Reconciliation (Stocktake Mode)
    The Idea: Periodic counting is a nightmare for staff.
    The Feature: A specialized view where they scan items and enter the "Physical Count." The system automatically calculates the difference and creates the "Manual Edit" records for them.
    The Result: It turns a 5-hour job into a 30-minute job.

- [ ] implement Audit Logs / Transfer History for moving users between stores
- [ ] phone login and notifications
- [ ] soft deletes
- [ ] metadata for ETA E-invoicing (V2/Regional)
- [ ] ability to scan barcodes vai camera 
- [ ] `variant_price_tiers` table: Support for multiple price tiers per variant (e.g., VIP price, special contract price). Prerequisite for PROMO-008 (Multiple price lists configurable per customer type).
- [ ] **Price change audit log: Track every price change with a `price_audit_logs` table (variant_id, field_changed, old_value, new_value, changed_by, changed_at) to prevent fraud and provide historical pricing data.**

— Octane optimization
    - [] static $cache = [] in getCachedOriginalInvoice will leak between requests under Octane consider using non-static property
    - [] static $cache = [] in SaleInvoiceForm.php will leak between requests under Octane consider using non-static property

- [ ] Activity logs

- [ ] **Unit of Measurement Enhancements:**
      - **Base Units & Conversions (V2):** Allow defining base units (e.g., Piece) and related composite units (e.g., Carton = 24 Pieces, Box = 12 Pieces) for advanced purchasing and inventory breakdown.
      - **Active/Inactive Status:** A toggle to disable unused units from appearing in dropdowns without deleting them and breaking historical records.
 
— [ ] POS Terminal
        - [v1.1] **Customer Scaling Optimization (`$customerList` On-Demand Search — Audit `2.3.6`):**
          - **Current Behavior:** `ManagesPosStoreAndCatalog.php` (`#L50`, `#L391`, `#L430-L435`) loads all active company customers into the `#[Locked] public array $customerList = []` Livewire property on mount and store change, serializing the entire customer directory on every Livewire request while `pos-terminal.blade.php` (`#L198`) filters client-side.
          - **Planned Fix for v1.1:**
            - Replace full-table hydration with a bounded initial slice (e.g., recent/top 30–50 active customers) plus an on-demand `searchCustomers(string $query = ''): array` RPC (`runPosRpc(..., notifyOnError: false)`, `->limit(30)` matching `name` or `phone` under `BelongsToCompany` + `->active()`).
            - Debounce Alpine's customer search input (~300ms) to call `searchCustomers()`, keeping `selectedCustomerId` / `selectedCustomerName` as the active selection source of truth (including draft rehydration) and updating Alpine directly when `createCustomer()` succeeds.
            - Verify `(company_id, is_active, name)` / `phone` indexes on `customers` for fast `LIKE` lookups.
        - [v1.1] **Refactor & Clean Code Standard for `PosTerminal` (including `HandlesPosCheckoutAndDrafts` Deduplication):**
          - Perform a dedicated refactoring and clean-code standardization pass across `PosTerminal` traits (`app/Filament/Concerns/PosTerminal/*`) and Blade/Alpine (`resources/views/filament/pages/pos-terminal.blade.php`).
          - Specifically extract the non-breaking inline duplication remaining inside `HandlesPosCheckoutAndDrafts.php` (`processCheckout()`, `holdCart()`, and Step 1 of `holdAndResumeDraft()`):
            - `resolveCheckoutDraftPermission(array $metaData): string` — deduplicate the `'update_sale_invoice'` vs `'create_sale_invoice'` ternary.
            - `buildValidatedCheckoutPayloads(array $cartData, array $metaData): array` — unify `(int) $this->storeId` / `(int) $this->user->company_id` injection, `validateCheckoutPayload()`, and `CartItemDTO` + `CheckoutMetaDataDTO` hydration (fixing missing `(int)` casts in `processCheckout()`).
            - `refreshHeldCartsCount(): void` & `notifyHeldCartSuccess(...)` — unify `$heldCartsCount` refresh and `pos.cart_held_success` toast dispatch.
        - [Future_Version] Hotkeys: The cashier interface must be fully navigable via full keyboard shortcuts (F-keys, arrows, Enter) without ever touching a mouse.
        - [Future_Version] Performance Optimization - (Future Version):
                In product search like [`PosTerminal`](./../app/Filament/Pages/PosTerminal.php#448)The combined `OR` condition between `fullNameSearch` and `barcodes` forces MySQL into full-table scans.
                Consider:
                1. Fast-Path Barcode Check: If ctype_alnum($this->search), query ProductBarcode index first;
                    only fallback to fullNameSearch if no barcode is found.
                 2. Hardware Scanner Interceptor: In Alpine, detect <30ms keypress bursts + Enter to dispatch 
                    instant addToCartByBarcode() without filtering catalog pagination.
                2. UI Mode Toggle: Add an explicit `[Name | Barcode]` filter toggle to isolate index usage.
        - [Future_Version]  Implement Full Dark Mode for POS Terminal
                **Description:**
                The POS Terminal currently only supports light mode styling, which causes a UI bug (invisible/white text on a white background in numeric inputs) for users who have Dark Mode enabled in their Filament account preferences (like the Store Manager account). To fix this comprehensively and improve the user experience, we need to fully implement Dark Mode for the POS interface.
                **Tasks:**
                - [ ] **Add a Theme Toggle Button:** Add a light/dark mode toggle button to the POS Terminal header (e.g., near the fullscreen and user profile icons) to allow users to switch themes directly from the POS interface.
                - [ ] **Implement Dark Mode Classes:** Update `pos-terminal.blade.php` to include Tailwind `dark:` variants for all UI elements (e.g., `dark:bg-gray-900`, `dark:text-white`, `dark:border-gray-700`).
                - [ ] **Fix Form Inputs:** Ensure all `<input>`, `<select>`, and `<textarea>` elements correctly handle dark mode (e.g., `dark:bg-gray-800 dark:text-gray-100 dark:border-gray-600`) so that numeric input text is always visible.
                - [ ] **Persist Theme State:** Ensure the theme toggle interacts correctly with the user's existing Filament theme preference or Alpine.js local storage state.
                - [ ] **Test Across Roles:** Verify the POS terminal looks correct in both modes for both Company Admin and Store Manager accounts.
        - [Future_Version] Payment `.z\Advanced Payment Methods, Split Payments & Anti-Fraud Tracking implementation_plan.md`
          - [ ] what payment methods should we include and how we will each method
          - [ ] multi payment method 
            - ![img_1.png](img_1.png)
          - [ ] payment methods reference and enhancements
            - when paying by none cash method, we need some ref for trust or record keeping or something that can verify that hte client has paid
              - and allow us to track the payment  and the reference for it in the future
              - like card number, bank account num, mobile wallet num or transaction id, or something like that or all of them
          - [ ] **Advanced Payment Methods & Tracking :** 
                Allow company admins/store managers to create and manage various payment methods (Bank Transfer, Vodafone Cash, Credit Card, etc.).
                - Require a unique **Receiver Identifier** for each method (e.g., last 4 digits of a bank account, mobile wallet number) to track exactly where funds are deposited.
                - Require a **Source Identifier** (e.g., buyer's bank account, mobile wallet, or card number) for transactions to verify the sender.
                - Add comprehensive payment tracking and auditing to ensure every single payment succeeds and prevent fraud/theft.
                - Alter the invoices and receipts to display the received payment account identifier (where the money was deposited).
  
- [ ] Advanced Cash management open/close shift/register v2 (post-revenue): 
        - [ ] Physical Registers / Terminals Table (registers — "Counter 1", "Counter 2", "Counter 3"):
          - What it is: Large supermarkets have 5+ PCs in the same branch. A registers table lets an admin register each physical counter so shifts belong to a physical machine/drawer (even if 2 cashiers share Counter #1 during a shift).
          - Why wait for v2: Tying a shift to (store_id, user_id) in v1 already handles small/medium stores cleanly (even with 2–3 PCs where each cashier logs into their own account) without adding an extra setup CRUD page.

        - [ ] Blind Count (Anti-Cheating Close Screen):
          - What it is: If the close screen shows Expected Cash: 4,850 before the cashier counts and the drawer actually holds 5,000 (e.g., an extra 150 from wrong change), a dishonest cashier could pocket the 150 and type 4,850 ("Balanced!"). With Blind Count, the cashier only sees a blank "Enter counted cash" input — they cannot see Expected Cash until after closing (or only the Manager sees the variance).
          - Good news: Blind count is actually trivial to include in v1 (just hiding Expected Cash on the close form — zero extra backend complexity) if you want it!

        - [ ] Manager PIN Override:
          - What it is: When a cashier triggers a sensitive action (like Petty Cash Out or Cash Drop), a popup lets the Store Manager walk over and enter a 4-digit PIN on the cashier's screen to approve it without logging the cashier out.
          - Why wait for v2: Needs hashed PIN columns, PIN management UI, lockout/rate-limiting, and approved_by audit trails. In v1, standard Spatie permissions already control who is allowed to perform each shift action.

        - [ ] Printable Thermal Z-Report Slip:
          - What it is: An 80mm thermal paper printout at shift close showing Float, Cash/Card/Wallet/InstaPay totals, Drops, Expected vs. Actual, Variance, and Cashier / Manager signature lines to wrap around the cash bundle for the safe.
          - Why wait for v2 (or v1.1): Managers already have the full Shift Summary screen in Filament. Adding a thermal Blade view later takes ~1 hour once Shift Lite is live.

        - [ ] Two-Way Back-Office Cash Shift ↔ Sale Invoice UI Traceability:
          - [ ] **`SaleInvoicesTable` `Cash Shift` Column:** Add a clickable `Cash Shift` (`#ID`) badge column (`toggleable(isToggledHiddenByDefault: true)`, visible only to users with `view_cash_shift`) linking directly to `CashShiftResource::getUrl('view', ['record' => $record->cash_shift_id])`.
          - [ ] **`ViewCashShift` Shift Invoices Section / RelationManager:** Add a read-only table/tab on `ViewCashShift` listing finalized `SaleInvoice` records linked via `sale_invoices.cash_shift_id` so managers investigating a variance can drill straight into individual invoices.


### Phase 5 — CRM & Promotions (Weeks 14–15)
- [ ] Customer profiles
- [ ] Store credit
- [ ] Basic promotions engine

### Phase 3.2 — interactions between stores/branches
- [ ] Transfer products across branches feature


### Phase 6 — Reports & Tax (Weeks 16–17)
  - [ ] Two-Stage Gap-Free Official Document Numbering (Finalize-Time Sequence): Assign temporary draft codes (e.g., `DRAFT-{id}`) on creation and consume `SequenceService::next()` only inside `finalize()` across all 4 document types (`SaleInvoice`, `SaleReturnInvoice`, `PurchaseInvoice`, `PurchaseReturn`), replacing v1.0 accepted-gap policy (`S11` / `FD-14`).
  - [ ] VAT report
  - [ ] Historical Tax Snapshotting on Orders (For later, but important)
  When a government changes a tax rate (e.g., KSA changing from 5% to 15% a few years ago), merchants simply update their tax_classes rate. However, past orders must not change. Recommendation: When we design the orders and order_items tables (later in the plan), we must ensure we save the exact tax_rate and tax_amount as static numbers on the order row at the moment of sale. We cannot just calculate it on the fly using the current product's tax class.

### Localization Roadmap — V2 Bilingual & V3 Global Multilingual (see `.z/doc/localization_rules.md`)
- [ ] **Version 2 — Full Bilingual Support (Arabic + English):**
  - Re-enable `APP_BILINGUAL_ENABLED=true` to unlock the dormant `*_en` form inputs/table columns, `LanguageSwitch`, POS language switcher, and Store `Localization` tab.
  - Design configurable company/store primary & secondary language settings (`ar` / `en`) with dynamic primary-required validation and optional secondary-language input (`NULL` dehydration for blank entries).
  - Consolidate admin catalog tables (`StoresTable`, `ProductCategoriesTable`, `BrandResource`, `AttributeResource`, `UnitOfMeasuresTable`) into a single stacked column (active locale bold on top, secondary language muted underneath).
  - Complete full English (`lang/en/`) copy audit and LTR visual QA across Filament panels, POS Terminal, and thermal receipts.
- [ ] **Version 3 — Full Global Multilingual Support (Any N Arbitrary Languages + Search Engine):**
  - Evolve localized storage behind `HasLocalizedName` from fixed `*_ar`/`*_en` columns to dynamic N-language storage (JSON column via `spatie/laravel-translatable`/MySQL JSON or a dedicated translations table) so merchants can configure any arbitrary set of languages (e.g., French, Turkish, Urdu, 3+ languages per product).
  - Add tenant-level language management UI (active languages, default language, dynamic required validation rules).
  - Integrate **Laravel Scout** (Meilisearch / Typesense) with dedicated search indexes for fast multi-language catalog search, typo tolerance, and Arabic character normalization (`أ/إ/ا`, `ة/ه`).
