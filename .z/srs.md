# Software Requirements Specification (SRS)
## Supermarket POS — SaaS Platform
**Product Name:** Market POS
**Stack:** Laravel + Filament
**Version:** 1.0 — Initial Release
**Region:** Egypt mainly and Arab Region (GCC & MENA)
**Date:** 2025

---

## 1. Introduction

### 1.1 Purpose

This document defines the requirements for **POS**, a SaaS-based Point of Sale system built for supermarkets operating in the Egypt and Arab region. The system is designed to be practical, fast to build, and easy to use — with room to grow.

### 1.2 What We Are Building (v1.0)

A web-based POS and back-office management system for supermarkets like **Mool**, built with **Laravel** (backend) and **Filament** (admin panel). It will be multi-tenant, meaning each supermarket chain gets their own isolated account.

### 1.3 What We Are NOT Building in v1.0

To keep things realistic, the following are **out of scope** for now:

- Mobile app
- Online ordering / delivery
- Self-checkout kiosk
- AI / forecasting
- E-commerce integration
- Loyalty mobile app
- EDI / ERP integration

> These will be added in future versions.

### 1.4 Suggested Tech Stack

| Layer                     | Technology                                       |
|---------------------------|--------------------------------------------------|
| Backend                   | Laravel 12                                       |
| Admin Panel / Back-office | Filament 4                                       |
| POS Terminal UI           | Laravel + Livewire (browser-based)               |
| Database                  | MySQL                                            |
| Cache                     | Redis                                            |
| Queue                     | Laravel Queue (Redis driver)                     |
| Storage                   | S3 or local disk                                 |
| Auth                      | Filament Auth, spaite roles and permpermissiosns |
| Deployment                | VPS / Laravel Forge / Hostinger                  |

---

## 2. Suggested Target Users

| User                     | Description                                                           |
|--------------------------|-----------------------------------------------------------------------|
| **Tenant Admin**         | The supermarket owner or IT manager. Sets up stores, users, products. |
| **Store-branch Manager** | Manages one store — inventory, staff, reports                         |
| **Cashier**              | Uses the POS terminal to process sales                                |
| **Stock Clerk**          | Receives goods, updates inventory                                     |
| **Accountant**           | Views reports and financial summaries                                 |

---

## 3. Multi-Tenancy Model

- Each supermarket chain (e.g., Mool) is a **tenant**
- Tenants are isolated by `tenant_id` on every database table
- Each tenant has:
    - Their own users and roles
    - Their own stores
    - Their own products and inventory
    - Their own settings (currency, language, tax)
---

## 4. Localization

Since the system targets the Arab region:

| Setting       | Details                                       |
|---------------|-----------------------------------------------|
| Languages     | Arabic (primary), English                     |
| RTL Support   | Yes — full RTL layout for Arabic              |
| Currency      | EGP (Primary for V1, configurable per tenant) |
| Date Format   | Gregorian (Hijri optional for V2)             |
| VAT           | 14% Egyptian VAT (configurable)               |
| Number Format | Arabic normal numerals optional               |

> Filament supports RTL and Arabic out of the box with minor config.

---

## 5. Functional Requirements

---

### 5.1 Authentication & Users

| ID           | Requirement                                                                       |
|--------------|-----------------------------------------------------------------------------------|
| AUTH-001     | Users register to the app                                                         |
| AUTH-002     | Users log in with email + password                                                |
| AUTH-003     | Failed login locks account after 5 attempts                                       |
| AUTH-004     | Each user is assigned one role (Admin, Manager, Cashier, Stock Clerk, Accountant) |
| AUTH-005     | Roles have predefined permissions (using Spatie Laravel Permission)               |
| AUTH-006     | Session expires after configurable inactivity period                              |
| ~~AUTH-007~~ | ~~Manager can override cashier actions~~                                          |

---

### 5.2 Store Management

| ID      | Requirement                                                |
|---------|------------------------------------------------------------|
| STR-001 | Tenant Admin can create and manage multiple store branches |
| STR-002 | Each store has: name, address, phone, working hours        |
| STR-003 | Each store has its own POS terminals                       |
| STR-004 | Each store has its own inventory                           |
| STR-005 | Store Manager is assigned to a specific store              |

---

### 5.3 Product & Catalog Management

| ID          | Requirement                                                                                                        |
|-------------|--------------------------------------------------------------------------------------------------------------------|
| PRD-001     | Create, edit, delete products                                                                                      |
| PRD-002     | Each product has: name (AR + EN), barcode, SKU, category, unit of measure, cost price, selling price, tax category |
| PRD-003     | Products can be assigned to categories (unlimited levels)                                                          |
| ~~PRD-004~~ | ~~Support product image upload~~                                                                                   |
| PRD-005     | Support multiple barcodes per product (EAN-13, EAN-8, QR)                                                          |
| PRD-006     | Support units of measure: piece, kg, gram, liter, pack                                                             |
| ~~PRD-007~~ | ~~Weighted products (sold by weight)~~                                                                             |
| PRD-008     | Bulk import products via Excel/CSV                                                                                 |
| PRD-009     | Export product list to Excel/CSV                                                                                   |
| PRD-010     | Mark products as active or inactive                                                                                |
| PRD-011     | Track product expiry date                                                                                          |

---

### 5.4 Inventory Management

| ID      | Requirement                                                                                            |
|---------|--------------------------------------------------------------------------------------------------------|
| INV-001 | Track stock quantity per product per store                                                             |
| INV-002 | Stock automatically decreases on each sale                                                             |
| INV-003 | Stock automatically increases on goods receiving                                                       |
| INV-004 | Manual stock adjustment with reason (damage, theft, expiry, correction)                                |
| INV-005 | Set minimum stock (reorder point) per product per store                                                |
| INV-006 | Low stock alert notification (in-app)                                                                  |
| INV-007 | Stock transfer between stores                                                                          |
| INV-008 | Stocktake (physical count) — create a count sheet, enter actual quantities, system calculates variance |
| INV-009 | View stock movement history per product                                                                |

---

### 5.5 Purchase Orders & Receiving

| ID     | Requirement                                                           |
|--------|-----------------------------------------------------------------------|
| PO-001 | Create purchase orders for vendors                                    |
| PO-002 | PO includes: vendor, products, quantities, expected cost price        |
| PO-003 | PO statuses: Draft → Sent → Partially Received → Received → Cancelled |
| PO-004 | Receive goods against a PO (full or partial)                          |
| PO-005 | On receiving, stock is updated automatically                          |
| PO-006 | Flag discrepancies (received more or less than ordered)               |
| PO-007 | Print or export PO as PDF                                             |

---

### 5.6 Vendor Management

| ID      | Requirement                                                                          |
|---------|--------------------------------------------------------------------------------------|
| VEN-001 | Create and manage vendor profiles                                                    |
| VEN-002 | Vendor details: name (AR + EN), contact person, phone, email, address, payment terms |
| VEN-003 | View all POs linked to a vendor                                                      |
| VEN-004 | View purchase history per vendor                                                     |

---

### 5.7 POS Terminal

> The POS runs in the browser (Livewire-based), full screen on the cashier's machine.

#### 5.7.1 Sales

| ID      | Requirement                                                     |
|---------|-----------------------------------------------------------------|
| POS-001 | Cashier logs in                                                 |
| POS-002 | Scan barcode to add item to cart                                |
| POS-003 | Search products by name or SKU                                  |
| POS-004 | Manually enter quantity per item                                |
| POS-005 | Remove item from cart                                           |
| POS-006 | Hold current transaction and start a new one (park)             |
| POS-007 | Recall a parked transaction                                     |
| POS-008 | Display subtotal, VAT amount, and total clearly                 |
| POS-009 | Display item name in Arabic                                     |
| POS-010 | For weighted items — cashier enters weight or connects to scale |

#### 5.7.2 Payments

| ID      | Requirement                                                                       |
|---------|-----------------------------------------------------------------------------------|
| PAY-001 | Accept cash — system calculates change                                            |
| PAY-005 | Record payment method for every transaction                                       |

> Card terminal integration (Stripe Terminal, HyperPay, etc.) will come later.

#### 5.7.3 Discounts

| ID       | Requirement                                                                 |
|----------|-----------------------------------------------------------------------------|
| DISC-001 | Apply percentage discount on a line item (manager authorization required)   |
| DISC-002 | Apply fixed amount discount on a line item (manager authorization required) |
| DISC-003 | Apply discount on entire transaction                                        |
| DISC-004 | Apply automatic promotions (if configured)                                  |

#### 5.7.4 Receipts

| ID      | Requirement                                                                                                |
|---------|------------------------------------------------------------------------------------------------------------|
| REC-001 | Print receipt on thermal printer via ESC/POS                                                               |
| REC-002 | Receipt includes: store name, date/time, cashier name, itemized list, VAT breakdown, total, payment method |
| REC-003 | Receipt supports Arabic text                                                                               |
| REC-004 | Option to email receipt to customer                                                                        |
| REC-005 | Reprint last receipt                                                                                       |
| REC-006 | Tenant can configure receipt header and footer                                                             |

#### 5.7.5 Returns & Exchanges

| ID      | Requirement                                                         |
|---------|---------------------------------------------------------------------|
| RET-001 | Look up original transaction by receipt number or date              |
| RET-002 | Select items to return (partial or full)                            |
| RET-003 | Refund to cash                                                      |
| RET-005 | Inventory is updated on return                                      |
| RET-006 | Return reason is required                                           |
| RET-007 | Support exchanges (negative quantity items combined with new items) |

#### 5.7.6 Cash Management

| ID       | Requirement                                                |
|----------|------------------------------------------------------------|
| CASH-001 | Cashier declares opening float at shift start              |
| CASH-002 | Cashier declares closing cash at shift end                 |
| CASH-003 | System calculates expected cash vs actual (over/short)     |
| CASH-004 | Cash drop during shift (with amount and reason)            |
| CASH-005 | Petty cash out (with amount and reason)                    |

---

### 5.8 Promotions & Pricing

| ID        | Requirement                                                               |
|-----------|---------------------------------------------------------------------------|
| PROMO-001 | Create product-level promotions (percentage off, fixed amount off)        |
| PROMO-002 | Create Buy X Get Y Free promotions                                        |
| PROMO-003 | Create multi-buy promotions (e.g., 3 for the price of 2)                  |
| PROMO-004 | Set promotion start and end dates                                         |
| PROMO-005 | Apply promotion to specific products or categories                        |
| PROMO-006 | Apply promotion to specific stores                                        |
| PROMO-007 | System auto-applies active promotions at POS                              |
| PROMO-008 | Multiple price lists (Retail, Wholesale) — configurable per customer type |

---

### 5.9 Customer Management (Basic CRM)

| ID      | Requirement                                               |
|---------|-----------------------------------------------------------|
| CRM-001 | Create customer profile: name, phone, email, address      |
| CRM-002 | Attach customer to a transaction at POS (search by phone) |
| CRM-003 | View customer purchase history                            |
| CRM-004 | ~~Store credit balance per customer~~                     |
| CRM-005 | Customer can be flagged as: Retail, Wholesale, VIP,...etc |

> Full loyalty program (points, tiers) will come later.

---

### 5.10 Employee Management

| ID      | Requirement                                                                  |
|---------|------------------------------------------------------------------------------|
| EMP-001 | Create and manage employee profiles                                          |
| EMP-002 | Employee details: name (AR + EN), national ID, role, store assignment, phone |
| EMP-003 | Clock-in / clock-out at POS terminal                                         |
| EMP-004 | View timesheet per employee                                                  |
| EMP-005 | View cashier performance: number of transactions, voids, discounts given     |
| EMP-006 | Assign POS credintails per cashier                                           |

---

### 5.11 Reporting

| ID      | Requirement                                 |
|---------|---------------------------------------------|
| REP-001 | Daily sales report (per store, per cashier) |
| REP-002 | Sales by product and category               |
| REP-003 | Sales by payment method                     |
| REP-004 | Z-Report (end of day closing report)        |
| REP-005 | X-Report (interim sales report)             |
| REP-006 | Stock level report                          |
| REP-007 | Low stock report                            |
| REP-008 | Stock movement report                       |
| REP-009 | Stocktake variance report                   |
| REP-010 | VAT report (total VAT collected per period) |
| REP-011 | Top selling products report                 |
| REP-012 | Returns and refunds report                  |
| REP-013 | Cashier cash reconciliation report          |
| REP-014 | Purchase orders report                      |
| REP-015 | All reports exportable to PDF and Excel     |

---

### 5.12 Tax (VAT) Management

| ID      | Requirement                                                     |
|---------|-----------------------------------------------------------------|
| TAX-001 | Configure VAT rate per tenant (e.g., 15% KSA, 5% UAE)           |
| TAX-002 | Assign tax category per product (taxable, zero-rated, exempt)   |
| TAX-003 | VAT is calculated and displayed separately on receipts          |
| TAX-004 | VAT compliant receipts (includes Tax Registration Number — TRN) |
| TAX-005 | VAT report for tax filing                                       |

---

### 5.13 SaaS / Tenant Management

| ID       | Requirement                                                                 |
|----------|-----------------------------------------------------------------------------|
| SAAS-001 | Super Admin can create, view, suspend, and delete tenants                   |
| SAAS-002 | Each tenant has an isolated back-office panel                               |
| SAAS-003 | Tenant settings: store name, logo, currency, language, VAT number, VAT rate |
| SAAS-004 | Super Admin can log in as any tenant (impersonation) for support            |
| SAAS-005 | Basic subscription management: Active, Suspended, Trial                     |
| SAAS-006 | Tenant trial period (e.g., 14 days)                                         |
| SAAS-007 | Suspend tenant access if subscription lapses                                |

> Full billing / payment integration for subscriptions (Stripe, etc.) will come in later.

---

## 6. Non-Functional Requirements

| ID      | Requirement                                                                                     |
|---------|-------------------------------------------------------------------------------------------------|
| NFR-001 | System must be fully usable in Arabic (RTL)                                                     |
| NFR-002 | POS screen should be responsive and work on touchscreen monitors                                |
| NFR-003 | POS transaction (scan to total) must complete in under 1 second                                 |
| NFR-004 | System should support up to 20 concurrent POS terminals per store in v1                         |
| NFR-005 | All sensitive data (passwords, tokens) must be encrypted                                        |
| NFR-006 | System must be accessible over HTTPS only                                                       |
| NFR-007 | Daily automated database backup                                                                 |
| NFR-008 | Role-based access strictly enforced on all routes and actions                                   |
| NFR-009 | ~~POS must continue to work in basic offline mode (cash sales only) and sync when reconnected~~ |

---

## 7. Filament Panel Structure

### 7.1 Panels

| Panel             | URL            | Description                         |
|-------------------|----------------|-------------------------------------|
| Super Admin Panel | `/super-admin` | Manage tenants, platform settings   |
| Tenant admin      | `/dashboard`   | Store management, products, reports |
| POS Terminal      | `/dashboard`   | Cashier-facing full-screen POS      |

### 7.2 Filament Resources (Back-office)

| Resource        | Description                     |
|-----------------|---------------------------------|
| Stores          | Manage store branches           |
| Products        | Product catalog                 |
| Categories      | Product categories              |
| Inventory       | Stock levels and adjustments    |
| Purchase Orders | PO creation and receiving       |
| Vendors         | Vendor management               |
| Customers       | Customer profiles               |
| Employees       | Staff management                |
| Promotions      | Discount and promotion rules    |
| Reports         | All report pages                |
| Settings        | Tenant configuration            |
| Users & Roles   | User management and permissions |

---

## 8. Database — Key Tables
tenants
stores
users
roles / permissions (Spatie)
products
product_categories
product_barcodes
inventory (store_id, product_id, quantity)
inventory_movements
purchase_orders
purchase_order_items
vendors
transactions
transaction_items
transaction_payments
customers
employees
shifts
cash_movements
promotions
promotion_rules
tax_categories
settings

---

## 9. Development Phases

> Note: V1 focuses heavily on the Customer/Tenant interfaces. Super Admin tools and SaaS billing will be pushed to a later iteration.



## current

- [] review front end 
  - blade, js, alpine
  - POS Math
  - front end validations


### Phase 3.1 — imports and Exports
- [ ] Export other items like "inventory movement", ...etc
- [ ] Bulk import products via Excel
- [ ] Export product list to Excel


### Phase 4.2 — Advanced Procurement (V2 / Later)
- [ ] Discrepancy flagging: ordered qty vs. received qty variance report
- [ ] PDF export of Purchase Invoice
- [ ] Vendor performance reporting (delivery accuracy, price consistency)


### Phase 6 — Reports & Tax (Weeks 16–17)
- [ ] Sales reports
- [ ] Stock reports
- [ ] Z/X reports
- [ ] PDF + Excel export
- [ ] Export invoices to Excel


### Phase 7 — Polish & Launch (Week 18)
- [ ] Arabic RTL testing
- [ ] POS performance tuning
- [ ] Security review
- [ ] Deployment
- [ ] Tenant onboarding flow



### Phase 8 - todo
- [ ] **Purchase Returns Unit Cost Override:** Allow users with a specific custom permission to override the `unit_cost` when returning items in a Purchase Return.
      - Add this custom permission to the company permissions.
      - Handle any side effects (e.g., recalculating totals, accounting for discrepancies) and further required actions.

- [ ] Low Stock Alerts — Dashboard widget + in-app notifications for items hitting their threshold. Quick win once the ledger exists.

- [ ] COGS (Cost of Goods Sold) Tracking (Later):
    - [ ] Link movements to purchase prices so the system can calculate accurate profit margins over time based on inventory flow (FIFO/LIFO).

- [ ] Visual Inventory Trends (Charts) — The "Wow" Factor
    The Idea: Humans are bad at reading tables but great at reading charts.
    The Feature: Add a small "Performance Chart" at the top of the ledger. It shows a line graph of the stock level for the selected variant over the last 30 days.
    The Result: A manager can instantly see: "Oh, we are selling this faster than we are buying it; we will run out in 3 days."

- [ ] Implement ShouldQueue on the NotifyLowStock notification. This offloads the delivery to your queue workers (Redis/Database), keeping the POS interface lightning fast.

- [ ] Robustness Check: Are we missing anything? see: **.z\stock_notifications_for_bulk_importing.md**
      One small edge case in the industry is Bulk Updates. If a manager imports 500 products at once, they might get 500 individual notifications.
      Enterprise standard: We could implement a "Buffer" or "Digest" system where, if more than X alerts fire in a minute, we send a single summary notification: "15 items hit low stock in Store A."
- [ ] Concurrency control(prices, stock qty,...etc)


- [ ] **Optimize Repeater Grid Space & UI in all Invoice Forms:**

- [ ] **Variant Stock Adjustment UX & Architecture Enhancements:** see: **.z\variant_stock_adjustment_enhancements.md**
      - Add inline `Adjust Stock` hint action on the variant edit `quantity` field (gated by `adjust_stock`) + optional "Set Exact Quantity" mode with optimistic concurrency guard, or evaluate setting/permission-gated ledger-backed inline edit.
      - Clean up `adjustStock` action (`Halt` on `InsufficientStockException`, exclude `OpeningStock` from manual reasons, native `HasLabel` enums).






- --------------------------------
- [ ] **delete store process: handle what should happen when deleting a store from a company**
- [ ] **delete user process: handle what should happen when deleting a user from a company or a store**
- [ ] **delete product process: handle what should happen when deleting a product**

---

### Recommended Execution Order to Reach MVP Fast (Check First)

> Track progress here first when starting a new chat. Each step links to its exact section and TODO item above so nothing is duplicated or ambiguous.

1. **Step 1 — Quick Safety & Correctness Fixes (1–2 days)**
   - [ ] Safe delete guards for Stores, Users, and Products → **Phase 8 - todo**: `delete store process: handle what should happen when deleting a store from a company`, `delete user process: handle what should happen when deleting a user from a company or a store`, `delete product process: handle what should happen when deleting a product`.
   - [ ] Complete `override_purchase_return_unit_cost` permission seeding & server-side enforcement → **Phase 8 - todo**: `Purchase Returns Unit Cost Override`.
   - [ ] Queue low-stock notifications (`implements ShouldQueue`) → **Phase 8 - todo**: `Implement ShouldQueue on the NotifyLowStock notification`.
   - [ ] Variant `adjustStock` safety cleanup (`Halt` rollback on `InsufficientStockException`, exclude `OpeningStock` from manual reasons) → **Phase 8 - todo**: `Variant Stock Adjustment UX & Architecture Enhancements` (`.z\variant_stock_adjustment_enhancements.md`).
   - [ ] Scoped Roles & Permissions enhancement [Scoped Roles & Permissions enhancement](.z/Scoped Roles & Permissions enhancement.md)
   - [ ] Disable user transfer between stores for MVP v1 (block `Store A -> Store B` & `Store A -> null`, restrict `UsersRelationManager` `AssociateAction` to unassigned users only, guard `null -> Store` first assignment, document v2 transfer spec in `Out of Scope for v1.md`) → [implementation_plan_disable_user_transfer_mvp.md](.z/implementation_plan_disable_user_transfer_mvp.md)

2. **Step 2 — MVP Reports & Dashboard (3–4 days)**
   - [ ] Dashboard KPIs + Low Stock widget → **Phase 8 - todo**: `Low Stock Alerts — Dashboard widget + in-app notifications for items hitting their threshold`.
   - [ ] Daily Sales Report (per store, per cashier, by payment method, net after returns) → **Phase 6 — Reports & Tax**: `Sales reports` (`REP-001`, `REP-003`, `REP-012`).
   - [ ] Stock Level & Low Stock Report → **Phase 6 — Reports & Tax**: `Stock reports` (`REP-006`, `REP-007`).
   - [ ] Daily Z/X Closing Summary Report → **Phase 6 — Reports & Tax**: `Z/X reports` (`REP-004`, `REP-005`, `REP-013`).

3. **Step 3 — Product Excel Import & Export (2–3 days — if onboarding real supermarkets directly)**
   - [ ] Bulk import products via Excel (suppressing low-stock notifications during bulk import) → **Phase 3.1 — imports and Exports**: `Bulk import products via Excel` (`PRD-008`).
   - [ ] Export product list to Excel → **Phase 3.1 — imports and Exports**: `Export product list to Excel` (`PRD-009`).

4. **Step 4 — Phase 7 Launch Prep & Final Sanity Checks (2–3 days)**
   - [ ] Tenant onboarding flow end-to-end verification → **Phase 7 — Polish & Launch**: `Tenant onboarding flow`.
   - [ ] Security & permissions review (tenant isolation, role permissions, HTTPS, login throttling) → **Phase 7 — Polish & Launch**: `Security review` (`NFR-005`, `NFR-006`, `NFR-008`).
   - [ ] Arabic RTL QA, POS performance/math/validation & concurrency sanity check → **Phase 7 — Polish & Launch**: `Arabic RTL testing`, `POS performance tuning`; **current**: `review front end` (blade, js, alpine, POS Math, front end validations); **Phase 8 - todo**: `Concurrency control(prices, stock qty,...etc)`.
   - [ ] Production deployment + automated daily database backups → **Phase 7 — Polish & Launch**: `Deployment` (`NFR-007`).

---




## 11. Assumptions

- Supermarkets bring their own hardware (receipt printer, barcode scanner, cash drawer)
- All hardware must support standard protocols (ESC/POS for printers)
- **Barcodes:** Scanners will function as native USB keyboards (plug-and-play).
- **Printing:** Receipt printing will utilize native browser print dialogs (cashier manually clicks "Print").
- Internet connection is available at all stores
- Initial deployment targets the **Egypt** market first
- VAT compliance follows standard Egyptian VAT (ETA integration planned for V2 if required)

---

*SuperPOS v1.0 SRS — Realistic Edition*
*Built with Laravel + Filament | Arab Region Focus*
