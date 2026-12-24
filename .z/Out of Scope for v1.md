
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
      - **Decimal Support:** Add an `allow_decimals` toggle. If enabled, allow the user to specify the `allowed_decimals` count (e.g., 2 for Meters, 3 for Grams). This ensures a clean UX (preventing cashiers from selling "1.5 Pieces") while cleanly handling weight/length measurements.
      - **Base Units & Conversions (V2):** Allow defining base units (e.g., Piece) and related composite units (e.g., Carton = 24 Pieces, Box = 12 Pieces) for advanced purchasing and inventory breakdown.
      - **Active/Inactive Status:** A toggle to disable unused units from appearing in dropdowns without deleting them and breaking historical records.
 
— [ ] POS Terminal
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
  - [ ] VAT report
  - [ ] Historical Tax Snapshotting on Orders (For later, but important)
  When a government changes a tax rate (e.g., KSA changing from 5% to 15% a few years ago), merchants simply update their tax_classes rate. However, past orders must not change. Recommendation: When we design the orders and order_items tables (later in the plan), we must ensure we save the exact tax_rate and tax_amount as static numbers on the order row at the moment of sale. We cannot just calculate it on the fly using the current product's tax class.
