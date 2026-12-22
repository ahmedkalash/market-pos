# Cash Shift & Sale Return — Domain Rules & Intentional Decisions

> **Purpose:** Concise single source of truth for cash-shift formulas, concurrency invariants, and intentional product decisions.
> **For Future Reviews / AI Sessions:** Read this file before flagging business-logic ambiguities — items in Section 3 are deliberate product-owner decisions, not accidental bugs.

---

## 1. Core Financial Formula & Reconciliation Invariants

```text
expected_cash = opening_float + cash_sales + total_cash_in - total_cash_out - cash_refund_drawer
```

- **Included in `expected_cash`:**
  - `opening_float`
  - Finalized `Cash` sale invoices (`cash_shift_id = shift.id`)
  - Manual inflows (`CashMovementType::CashIn`)
  - Manual outflows (`CashMovementType::CashDrop`, `CashMovementType::PettyCashOut`, `CashMovementType::CashRefund`)
  - Finalized `Cash` sale returns where `refund_cash_source = CashSource::Drawer`
- **Excluded from `expected_cash` (tracked for reporting only):**
  - Non-cash sales and refunds (`Card`, `MobileWallet`, `Instapay`)
  - Finalized `Cash` sale returns where `refund_cash_source = CashSource::StoreSafe`
  - Draft / held carts and records finalized with `cash_shift_id = null`
- **Variance:** `variance = actual_cash - expected_cash` (`< 0` Short, `> 0` Over, `= 0` Balanced).

---

## 2. Concurrency, Locking & Database Invariants

1. **Canonical Lock Order (Never Invert):**
   `cash_shifts` → `sale_return_invoices` → `sale_invoices` → `product_variants`
2. **MySQL Partial Unique Lock (`cash_shifts.open_lock`):**
   `UNIQUE(company_id, store_id, user_id, open_lock)` where `open_lock = 1` for `open` shifts and `NULL` for `closed` shifts (enforced automatically in `CashShift::booted()` `static::saving`). Because MySQL allows multiple `NULL`s in a unique index, a user can have **at most 1 open shift** per store/company while keeping unlimited closed history.
3. **Idempotency & Immutability:**
   Finalizing an already-finalized sale/return or closing an already-closed shift is guarded inside the locked transaction. Finalized financial documents and closed shifts are never hard-deleted or mutated retroactively.
4. **Fail-Loudly Breakdown Aggregation:**
   `CashShiftService::getShiftBreakdown()` throws a `\RuntimeException` if it encounters an unrecognized `payment_method`, `CashMovementType`, `refund_method`, or missing/unrecognized `refund_cash_source` on a shift-linked Cash return — never silently omitting amounts from buckets.

---

## 3. Intentional Product Decisions (Not Bugs — Do Not Change Without Approval)

- **D1 — Two Shift Setting Keys Only (`pos_require_open_shift`, `back_office_require_open_shift`):**
  POS checkout follows `pos_require_open_shift`. Back-office Sale Invoices **and all Sale Returns** (including returns launched via POS `F9`) follow `back_office_require_open_shift`. *Why:* All returns happen on the back-office screen; avoiding a 3rd key keeps store settings simple. The POS return modal shows an amber hint when `back_office_require_open_shift = true` and no shift is open.
- **D2 — Cash Source (`Drawer` / `StoreSafe`) Only Exists When Finalizing With an Open Shift:**
  `SaleInvoiceService::finalizeReturn()` is the single source of truth:
  - `refund_method !== Cash` → `refund_cash_source = null`.
  - `refund_method === Cash` and `$activeShift === null` (store allows it) → `cash_shift_id = null` and `refund_cash_source = null` automatically (even if the Draft previously saved a source; the confirmation modal warns the user dynamically when clearing a saved Draft source).
  - `refund_method === Cash` and `$activeShift !== null` → `refund_cash_source` is required (`Drawer` or `StoreSafe`); if missing on a Draft, finalization throws a clear error telling the user to edit and choose a source.
  - Finalize confirmation modals stay schema-free (no extra selects or toggles).
- **D3 — Manual `CashMovementType::CashRefund` Coexists With Formal Sale Return Drawer Refunds:**
  Manual `CashRefund` remains available for ad-hoc non-invoice refunds, guided by helper text warning cashiers not to duplicate formal Sale Returns.
- **D4 — Default `Cashier` Role Permissions:**
  Default `Cashier` role includes back-office `sale_return` permissions (`view_any`, `view`, `create`, `update`, `finalize`, excluding `delete`) so cashiers can finish POS `F9` returns directly. Companies wanting manager-only approval can uncheck `finalize_sale_return` per company role.
- **D5 — Blind Self-Close vs. Manager Force-Close Visibility:**
  Cashiers closing their own shift (without `view_cash_shift`) perform a strict blind count (`expected_cash` hidden). Managers performing Force-Close (`force_close_cash_shift`) intentionally see `expected_cash_preview` because they already hold `view_cash_shift`.
- **D6 — Company-Level Users Follow Store Shift Rules (No Exemption):**
  Company-level users follow the selected store's shift settings and manage per-store shifts via `HeaderCashShiftSwitcher` or the POS store switcher.

---

## 4. Fresh AI Review Prompt Hook

> Before flagging product ambiguities or questioning business rules, read `.z/cash_shift_rules.md` (and `.z/sale_invoice_pos_rules.md`) so you know our intentional product decisions and can audit whether the code strictly matches them.
