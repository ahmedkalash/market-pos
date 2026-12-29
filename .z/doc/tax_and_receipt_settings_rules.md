# Tax Feature Freeze, Invoice Numbering & Thermal Receipt Display Settings — Domain Rules & Decision Log

> **Last Updated:** 2026-12-29
>
> **Purpose:** This document is the **single source of truth** and **decision log** for:
> 1. The **MVP Tax Feature Freeze** (Option 2 — Clean Freeze) across database schema, UI, onboarding, seeders, factories, and services.
> 2. **Invoice Numbering** (`SequenceService` + `SequenceType` and the complete removal of `companies.invoice_prefix`).
> 3. **Thermal Receipt Display Settings** (`receipt_show_logo` and `receipt_show_address` wiring across all four printable document types).
>
> **Authority:** Every schema column, migration filename, service invariant, UI removal, rendering contract, and test case in this document has been verified directly against the **live implemented codebase**.
>
> **For Future Developers & Fresh AI Sessions:** Read Section 2 before auditing, re-enabling tax features, or modifying receipt printing/numbering. Decisions `T1`–`T6` and `R1`–`R3` are **intentional product-owner decisions**, not bugs, and must not be altered without explicit approval.

---

## Table of Contents

1. [Executive Summary & Current MVP Status](#1-executive-summary--current-mvp-status)
2. [Decision Log (Intentional Product Decisions)](#2-decision-log-intentional-product-decisions)
3. [Database Schema: Active, Dormant & Dropped Columns](#3-database-schema-active-dormant--dropped-columns)
4. [Runtime Invariants & Performance Cleanups](#4-runtime-invariants--performance-cleanups)
5. [Thermal Receipt Rendering Contract](#5-thermal-receipt-rendering-contract)
6. [V2 Re-Activation Guide](#6-v2-re-activation-guide)
7. [Application Layer File Map & Test Suite Coverage Map](#7-application-layer-file-map--test-suite-coverage-map)

---

## 1. Executive Summary & Current MVP Status

In the Egyptian SME retail market, shops handle VAT differently (or rely on separate accounting/ETA tooling). Shipping a half-implemented VAT UI creates active confusion and erodes merchant trust — for example, showing a **"Tax Included"** badge at checkout or forcing users to pick **"Standard (14%)"** on every product while invoices silently calculate `0%`.

We evaluated three architectural options and executed **Option 2 — Clean Freeze**:

| Option | Approach | Outcome |
|---|---|---|
| Option 1: UI-Only Hiding *(Rejected — naive)* | Keep `products.tax_class_id NOT NULL` and silently assign `"Standard (14%)"` behind the scenes | Rejected: pollutes every MVP product with fake 14% tax metadata and keeps dummy `TaxClass` seeding mandatory |
| **Option 2: Clean Freeze *(Implemented)*** | **1 surgical migration** making `products.tax_class_id` nullable (`nullOnDelete`); remove all misleading/dead tax UI, copy, wasted eager loads, and 14% seeding; keep dormant schema columns at `0.00` / `NULL` | **Implemented & verified:** zero fake tax claims, clean `NULL` classification for future V2 migration, minimal blast radius |
| Option 3: Full Nuclear Purge *(Rejected — over-churn)* | Drop `tax_classes` and ~16 columns across 8 tables; delete `TaxClass` model/factory | Rejected: unnecessary churn across 37+ test files before MVP launch and higher re-migration cost if customers request VAT |

**Related cleanup completed alongside the tax freeze:**
- Dropped the dead, risky `companies.invoice_prefix` column and UI field (standardized numbering is owned exclusively by `SequenceService`).
- Wired the existing `receipt_show_logo` and `receipt_show_address` toggles into `PrintInvoiceController` and `thermal-receipt.blade.php`.

---

## 2. Decision Log (Intentional Product Decisions)

> Do **not** revert or "fix" any item below without explicit product-owner approval.

| ID | Area | Decision | Rationale |
|---|---|---|---|
| **T1** | Calculation Engine | Tax calculation is **frozen at `0.00`** across [SaleInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php), [PurchaseInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/PurchaseInvoiceService.php), [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php), seeders, and [SaleInvoiceItemFactory.php](file:///d:/Herd/markt_pos/database/factories/SaleInvoiceItemFactory.php). | Guarantees consistent zero-tax math everywhere until real customer demand defines exact inclusive/exclusive/ETA rules. |
| **T2** | Product Classification | `products.tax_class_id` is **nullable** with `nullOnDelete()` via migration `2026_12_29_230459_make_tax_class_id_nullable_on_products_table.php`. [ProductFactory.php](file:///d:/Herd/markt_pos/database/factories/ProductFactory.php) defaults to `null`. | Keeps MVP products cleanly unclassified (`NULL`) instead of silently polluted with `"Standard (14%)"`, and allows deleting legacy `TaxClass` rows without FK restriction errors. |
| **T3** | Dormant Schema | Dormant tax schema (`tax_classes` table, zero-default invoice/return columns, `companies.{vat_number,tax_label,tax_is_inclusive,receipt_show_vat_number}`, `stores.receipt_show_vat_number`) is **retained** with zero speculative feature-flag UI scaffolding. | Costs zero runtime overhead and avoids rewriting 37+ existing test files before MVP launch. No `config('features.tax_enabled')` flags exist intentionally. |
| **T4** | UI & Live Copy | All misleading or dead tax UI and live helper copy have been **removed**: POS `tax_included` badge, Company Settings `Taxation` tab & `receipt_show_vat_number`, Store Settings `receipt_show_vat_number`, Product `tax_class_id` select/column/filter, and `+ Tax` wording in live `sale_invoice` copy. | Prevents merchants from seeing controls that do nothing or claims (`Tax Included`) that are false. |
| **T5** | B2B Contact Metadata | `vendors.tax_number` and `customers.tax_number` remain **visible and editable** as optional B2B contact/directory metadata. | They perform zero tax math. Wholesale/B2B shops legitimately store a supplier's or corporate customer's TRN (`الرقم الضريبي`) for external accounting. |
| **T6** | Dormant Lang Files & Seeders | Dormant translation files/keys (`lang/*/tax_class.php`, unused keys in `app.php`, `company_settings.php`, `store_settings.php`) are **left untouched** to avoid churn. Onboarding ([RegisterCompany.php](file:///d:/Herd/markt_pos/app/Filament/Pages/Auth/RegisterCompany.php)) and demo seeders ([DemoCompanySeeder.php](file:///d:/Herd/markt_pos/database/seeders/DemoCompanySeeder.php), [DemoDevelopmentDataSeeder.php](file:///d:/Herd/markt_pos/database/seeders/DemoDevelopmentDataSeeder.php)) **do not seed** `"Standard (14%)"` `TaxClass` records or 14% demo documents. | Only live visible copy needed changing; new companies and seeded demo datasets stay strictly tax-free (`0%`, `tax_class_id = null`). |
| **R1** | Invoice Numbering | `companies.invoice_prefix` is **completely removed** from the DB (migration `2026_12_29_231716_drop_invoice_prefix_from_companies_table.php`), [Company.php](file:///d:/Herd/markt_pos/app/Models/Company.php), [CompanySettingsPage.php](file:///d:/Herd/markt_pos/app/Filament/Pages/CompanySettingsPage.php), and `en`/`ar` lang files. All document numbering is owned exclusively by [SequenceService.php](file:///d:/Herd/markt_pos/app/Services/SequenceService.php) and [SequenceType.php](file:///d:/Herd/markt_pos/app/Enums/SequenceType.php). | The field was dead (never read), mismatched the 4 separate document series (`SI`, `SR`, `PI`, `PR`), had no format validation, and risked mid-year audit discontinuities. *(Legacy `companies.invoice_next_number` remains unused in the DB.)* |
| **R2** | Receipt Logo Toggle | `receipt_show_logo` is controlled per store via `Store::shouldShowLogo()`, reads `company.logo` from the `public` disk (uploaded with `->visibility('public')` in [CompanySettingsPage.php](file:///d:/Herd/markt_pos/app/Filament/Pages/CompanySettingsPage.php)), checks `Storage::disk('public')->exists($logoPath)`, and prints with monochrome CSS (`filter: grayscale(100%) contrast(140%);`). | Prevents broken `<img>` tags when no file exists and avoids Filament's private-visibility default. |
| **R3** | Receipt Address Toggle | `receipt_show_address` is controlled per store via `Store::shouldShowAddress()`, uses `store.address` directly with **no fallback** to `company.address`, trims whitespace, and renders `{!! nl2br(e($receiptAddress)) !!}`. | Matches the repository's explicit non-inheritance store settings policy (verified in [StoreSettingsTest.php](file:///d:/Herd/markt_pos/tests/Feature/StoreSettingsTest.php)) and prevents XSS while preserving multi-line addresses. |

---

## 3. Database Schema: Active, Dormant & Dropped Columns

| Table | Column / Object | Status | Details / Migration |
|---|---|---|---|
| `products` | `tax_class_id` | **Active (Nullable / Dormant Data)** | Changed to `nullable()` with `nullOnDelete()` FK via `2026_12_29_230459_make_tax_class_id_nullable_on_products_table.php` (reversible `down()`). Defaults to `NULL` in forms, seeders, and `ProductFactory`. |
| `tax_classes` | Table & `TaxClass` model | **Dormant** | Retained untouched; no longer seeded by `RegisterCompany`, `DemoCompanySeeder`, or `ProductFactory`. |
| `sale_invoices` | `total_before_tax`, `total_tax_amount` | **Dormant (Frozen at `0.00` tax)** | Retained; `total_tax_amount` is always `0.00` and `total_before_tax` equals net items subtotal after discounts. |
| `sale_invoice_items` | `tax_rate`, `tax_amount` | **Dormant (Frozen at `0.00`)** | Retained; always written as `0.00` by services and `SaleInvoiceItemFactory`. |
| `purchase_invoices` / `purchase_invoice_items` | `total_before_tax`, `total_tax_amount`, `tax_rate`, `tax_amount` | **Dormant (Frozen at `0.00` tax)** | Retained; always written as `0.00` by `PurchaseInvoiceService` and `DemoDevelopmentDataSeeder`. |
| `purchase_returns` / `purchase_return_items` | `total_before_tax`, `total_tax_amount`, `tax_rate`, `tax_amount` | **Dormant (Frozen at `0.00` tax)** | Retained; always written as `0.00` by `PurchaseInvoiceService` and `DemoDevelopmentDataSeeder`. |
| `sale_return_invoices` / `sale_return_invoice_items` | *(none)* | **N/A** | Built post-freeze with zero tax columns. |
| `companies` | `vat_number`, `tax_label`, `tax_is_inclusive`, `receipt_show_vat_number` | **Dormant** | Retained in DB/model; removed from `CompanySettingsPage` UI and `RegisterCompany` writes. |
| `companies` | `invoice_prefix` | **Dropped** | Dropped via `2026_12_29_231716_drop_invoice_prefix_from_companies_table.php` (reversible `down()`). Removed from `Company::$fillable`, `CompanySettingsPage`, and `en`/`ar` lang files. |
| `companies` | `invoice_next_number` | **Dormant (Legacy)** | Not rendered in UI and never read by `SequenceService`. Candidate for future cleanup if desired. |
| `stores` | `receipt_show_vat_number` | **Dormant** | Retained in DB/model; removed from `StoreSchema` UI; unused `Store::shouldShowVatNumber()` method removed. |
| `stores` | `receipt_show_logo`, `receipt_show_address` | **Active** | Actively read by `PrintInvoiceController` via `Store::shouldShowLogo()` and `Store::shouldShowAddress()`. |
| `vendors` | `tax_number` | **Active (B2B Metadata)** | Optional supplier TRN field retained in `VendorForm` and `VendorsTable`. Zero math impact. |
| `customers` | `tax_number` | **Active (B2B Metadata)** | Optional customer TRN field retained in `CustomerForm` and `CustomersTable`. Zero math impact. |

### Standardized Document Numbering (`SequenceService` + `SequenceType`)

| Document Type | Enum Case | Prefix | Example Format |
|---|---|---|---|
| Sale Invoice | `SequenceType::SaleInvoice` | `SI` | `SI-2026-000001` |
| Sale Return | `SequenceType::SaleReturn` | `SR` | `SR-2026-000001` |
| Purchase Invoice | `SequenceType::PurchaseInvoice` | `PI` | `PI-2026-000001` |
| Purchase Return | `SequenceType::PurchaseReturn` | `PR` | `PR-2026-000001` |

---

## 4. Runtime Invariants & Performance Cleanups

- **Removed dead `.taxClass` eager loads** in:
  - [SaleInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php) (`prepareInvoiceForCalculation()`)
  - [PurchaseInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/PurchaseInvoiceService.php) (`recalculateTotals()`, `finalize()`, `recalculateReturnTotals()`)
  - [SaleInvoiceForm.php](file:///d:/Herd/markt_pos/app/Filament/Resources/SaleInvoices/Schemas/SaleInvoiceForm.php)
  - [PurchaseInvoiceForm.php](file:///d:/Herd/markt_pos/app/Filament/Resources/PurchaseInvoices/Schemas/PurchaseInvoiceForm.php)
- **Updated stale docblocks** in `SaleInvoiceService`, `PurchaseInvoiceService`, and `PurchaseInvoiceForm` to accurately describe frozen `0.0` tax calculation for MVP.
- **Removed dead UI artifacts:**
  - Commented-out `has_tax` filter in [PurchaseInvoicesTable.php](file:///d:/Herd/markt_pos/app/Filament/Resources/PurchaseInvoices/Tables/PurchaseInvoicesTable.php).
  - Unused `total_before_tax` and `total_tax_amount` keys from `refreshFormData([...])` in [ViewSaleInvoice.php](file:///d:/Herd/markt_pos/app/Filament/Resources/SaleInvoices/Pages/ViewSaleInvoice.php), [EditSaleInvoice.php](file:///d:/Herd/markt_pos/app/Filament/Resources/SaleInvoices/Pages/EditSaleInvoice.php), [ViewPurchaseInvoice.php](file:///d:/Herd/markt_pos/app/Filament/Resources/PurchaseInvoices/Pages/ViewPurchaseInvoice.php), and [ViewPurchaseReturn.php](file:///d:/Herd/markt_pos/app/Filament/Resources/PurchaseReturns/Pages/ViewPurchaseReturn.php).
  - Unused `Store::shouldShowVatNumber()` in [Store.php](file:///d:/Herd/markt_pos/app/Models/Store.php).
  - `pos.tax_included` badge on the Total Payable card in [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php).
- **Fixed standalone demo seeding** in [DemoDevelopmentDataSeeder.php](file:///d:/Herd/markt_pos/database/seeders/DemoDevelopmentDataSeeder.php):
  - Removed `TaxClass` parameter from `seedBarcodeEdgeCaseVariants()` (only `UnitOfMeasure` remains required).
  - Fixed all seeded `PurchaseInvoice`, `PurchaseInvoiceItem`, `PurchaseReturn`, and `PurchaseReturnItem` rows to `0` tax with `total_amount == total_before_tax` and `line_total == subtotal`.
  - Added missing `company_id` / `store_id` attributes on seeded products, variants, and barcodes so the seeder executes cleanly without an authenticated user.

---

## 5. Thermal Receipt Rendering Contract

All four printable document types (`SaleInvoice`, `SaleReturn`, `PurchaseInvoice`, `PurchaseReturn`) share [PrintInvoiceController.php](file:///d:/Herd/markt_pos/app/Http/Controllers/PrintInvoiceController.php) and [thermal-receipt.blade.php](file:///d:/Herd/markt_pos/resources/views/print/layouts/thermal-receipt.blade.php):

1. **Eager Loading:** Controller loads `'store.company'` alongside `'items.variant.product'`, `'createdBy'`, and `'extraItems'`.
2. **`resolveLogoUrl(?Store $store): ?string`:**
   - Returns `null` if `! $store || ! $store->shouldShowLogo()`.
   - Trims `$store->company?->logo`; returns `null` if empty or missing on `Storage::disk('public')`.
   - Returns `Storage::disk('public')->url($logoPath)`.
3. **`resolveReceiptAddress(?Store $store): ?string`:**
   - Returns `null` if `! $store || ! $store->shouldShowAddress()`.
   - Trims `$store->address`; returns `null` if empty (**no fallback** to `company.address`).
4. **Blade Layout:**
   - `.logo` uses `max-width: 60mm; max-height: 20mm; margin: 0 auto 10px auto; display: block; filter: grayscale(100%) contrast(140%);`.
   - Logo `<img>` renders above `$store->name` when `$logoUrl` is non-empty.
   - Address renders inside `.receipt-address` below `$store->name` using `{!! nl2br(e($receiptAddress)) !!}` when `$receiptAddress` is non-empty.
   - Existing `$store->receipt_header` and `$store->receipt_footer` continue to render independently.
5. **Upload & Deployment Requirement:**
   - `FileUpload::make('logo')` in [CompanySettingsPage.php](file:///d:/Herd/markt_pos/app/Filament/Pages/CompanySettingsPage.php) specifies `->disk('public')->directory('logos')->visibility('public')`.
   - Ensure `php artisan storage:link` is present in local/staging/production environments so uploaded logos resolve publicly.

---

## 6. V2 Re-Activation Guide

When real market feedback confirms how VAT / ETA e-receipt compliance should work:

1. **Legacy Data Separation:** Query `products.tax_class_id IS NULL` to cleanly identify all products created during the tax-free MVP phase without guessing whether they were exempt or 14% VAT.
2. **Archived Draft Notes:** [implementation_plan_tax_handling.md](file:///d:/Herd/markt_pos/.z/implementation_plan_tax_handling.md) contains superseded early V4 brainstorm notes (inclusive/exclusive modes, vendor defaults, rounding, `DECIMAL(15,4)`). Treat it strictly as historical reference — re-validate every rule against real Egyptian merchant/ETA requirements before designing V2.
3. **Custom Invoice Prefixes (if ever requested):** Do **not** restore a global free-text `invoice_prefix`. Store per-type prefixes with strict validation (`^[A-Z0-9-]{2,6}$`) and lock editing after the first document of that type is issued.

---

## 7. Application Layer File Map & Test Suite Coverage Map

### Key Modified & Added Files
- **Migrations:**
  - [2026_12_29_230459_make_tax_class_id_nullable_on_products_table.php](file:///d:/Herd/markt_pos/database/migrations/2026_12_29_230459_make_tax_class_id_nullable_on_products_table.php)
  - [2026_12_29_231716_drop_invoice_prefix_from_companies_table.php](file:///d:/Herd/markt_pos/database/migrations/2026_12_29_231716_drop_invoice_prefix_from_companies_table.php)
- **Models & Controllers:**
  - [Company.php](file:///d:/Herd/markt_pos/app/Models/Company.php), [Store.php](file:///d:/Herd/markt_pos/app/Models/Store.php)
  - [PrintInvoiceController.php](file:///d:/Herd/markt_pos/app/Http/Controllers/PrintInvoiceController.php)
- **Services:**
  - [SaleInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/SaleInvoiceService.php), [PurchaseInvoiceService.php](file:///d:/Herd/markt_pos/app/Services/PurchaseInvoiceService.php), [PosCheckoutService.php](file:///d:/Herd/markt_pos/app/Services/PosCheckoutService.php)
  - [SequenceService.php](file:///d:/Herd/markt_pos/app/Services/SequenceService.php), [SequenceType.php](file:///d:/Herd/markt_pos/app/Enums/SequenceType.php)
- **Filament Pages, Resources & Views:**
  - [CompanySettingsPage.php](file:///d:/Herd/markt_pos/app/Filament/Pages/CompanySettingsPage.php), [RegisterCompany.php](file:///d:/Herd/markt_pos/app/Filament/Pages/Auth/RegisterCompany.php)
  - [StoreSchema.php](file:///d:/Herd/markt_pos/app/Filament/Resources/Stores/Schemas/StoreSchema.php), [ProductForm.php](file:///d:/Herd/markt_pos/app/Filament/Resources/Products/Schemas/ProductForm.php), [ProductsTable.php](file:///d:/Herd/markt_pos/app/Filament/Resources/Products/Tables/ProductsTable.php)
  - [SaleInvoiceForm.php](file:///d:/Herd/markt_pos/app/Filament/Resources/SaleInvoices/Schemas/SaleInvoiceForm.php), [ViewSaleInvoice.php](file:///d:/Herd/markt_pos/app/Filament/Resources/SaleInvoices/Pages/ViewSaleInvoice.php), [EditSaleInvoice.php](file:///d:/Herd/markt_pos/app/Filament/Resources/SaleInvoices/Pages/EditSaleInvoice.php)
  - [PurchaseInvoiceForm.php](file:///d:/Herd/markt_pos/app/Filament/Resources/PurchaseInvoices/Schemas/PurchaseInvoiceForm.php), [PurchaseInvoicesTable.php](file:///d:/Herd/markt_pos/app/Filament/Resources/PurchaseInvoices/Tables/PurchaseInvoicesTable.php), [ViewPurchaseInvoice.php](file:///d:/Herd/markt_pos/app/Filament/Resources/PurchaseInvoices/Pages/ViewPurchaseInvoice.php)
  - [ViewPurchaseReturn.php](file:///d:/Herd/markt_pos/app/Filament/Resources/PurchaseReturns/Pages/ViewPurchaseReturn.php)
  - [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php), [thermal-receipt.blade.php](file:///d:/Herd/markt_pos/resources/views/print/layouts/thermal-receipt.blade.php)
- **Factories & Seeders:**
  - [ProductFactory.php](file:///d:/Herd/markt_pos/database/factories/ProductFactory.php), [SaleInvoiceItemFactory.php](file:///d:/Herd/markt_pos/database/factories/SaleInvoiceItemFactory.php)
  - [DemoCompanySeeder.php](file:///d:/Herd/markt_pos/database/seeders/DemoCompanySeeder.php), [DemoDevelopmentDataSeeder.php](file:///d:/Herd/markt_pos/database/seeders/DemoDevelopmentDataSeeder.php)
- **Translations Updated:**
  - [sale_invoice.php (en)](file:///d:/Herd/markt_pos/lang/en/sale_invoice.php), [sale_invoice.php (ar)](file:///d:/Herd/markt_pos/lang/ar/sale_invoice.php)
  - [app.php (en)](file:///d:/Herd/markt_pos/lang/en/app.php), [app.php (ar)](file:///d:/Herd/markt_pos/lang/ar/app.php), [company_settings.php (en)](file:///d:/Herd/markt_pos/lang/en/company_settings.php), [company_settings.php (ar)](file:///d:/Herd/markt_pos/lang/ar/company_settings.php)

### Test Suite Coverage Map

| Test File | What It Verifies |
|---|---|
| [TaxFreezeTest.php](file:///d:/Herd/markt_pos/tests/Feature/TaxFreezeTest.php) (9 tests) | Product form/table hide `tax_class_id` and save `NULL`; `nullOnDelete()` FK behavior; Company/Store settings hide tax fields; `RegisterCompany` creates 0 `TaxClass` rows; `SaleInvoiceService`, `PurchaseInvoiceService`, and `PosCheckoutService` calculate `0.00` tax with `tax_class_id = null`; POS checkout hides `tax_included` badge; Vendor/Customer retain optional `tax_number`; factory defaults |
| [DemoDevelopmentDataSeederTest.php](file:///d:/Herd/markt_pos/tests/Feature/DemoDevelopmentDataSeederTest.php) (3 tests) | Idempotent QA variant seeding without `TaxClass`; rejects `null` `UnitOfMeasure` without orphans; `DemoCompanySeeder` + `DemoDevelopmentDataSeeder` seed 0 `TaxClass` rows, `tax_class_id = null` on products, and zero-tax purchase invoices/returns |
| [CompanySettingsTest.php](file:///d:/Herd/markt_pos/tests/Feature/CompanySettingsTest.php) (3 tests) | Access control, working hours save, `companies.invoice_prefix` dropped from schema and absent from form |
| [StoreSettingsTest.php](file:///d:/Herd/markt_pos/tests/Feature/StoreSettingsTest.php) | Independent store settings save without `receipt_show_vat_number`, manual pull from company |
| [ThermalReceiptDisplaySettingsTest.php](file:///d:/Herd/markt_pos/tests/Feature/Invoices/ThermalReceiptDisplaySettingsTest.php) (11 tests) | Logo/address ON & OFF combinations, store override precedence, null/whitespace/missing file handling, XSS escaping & newlines, no fallback to company address, all 4 printable document types, `FileUpload` `public` disk & visibility |
| [PrintInvoiceAuthorizationTest.php](file:///d:/Herd/markt_pos/tests/Feature/Invoices/PrintInvoiceAuthorizationTest.php) | Auth, invalid type 404, permission check, and cross-tenant isolation on `invoice.print` |

### Latest Targeted Verification Runs (2026-12-29)
- Tax Freeze suite (`TaxFreezeTest`, `StoreSettingsTest`, `CompanySettingsTest`, `StoreResourceTest`, `DemoDevelopmentDataSeederTest`, `SaleInvoiceServiceTest`, `PurchaseInvoiceServiceTest`, `PosTerminalCheckoutTest`, `ProductTenantTest`, `CustomerResourceTest`): **92 passed, 1 skipped** (pre-existing skip in `StoreSettingsTest`), plus final `TaxFreezeTest` re-run: **9 passed (75 assertions)** — 0 failures.
- `invoice_prefix` removal suite (`CompanySettingsTest`, `TaxFreezeTest`, `StoreSettingsTest`): **17 passed, 1 skipped** (112 assertions) — 0 failures.
- Thermal receipt toggles suite (`ThermalReceiptDisplaySettingsTest`, `PrintInvoiceAuthorizationTest`, `CompanySettingsTest`, `StoreSettingsTest`, `StoreResourceTest`): **28 passed, 1 skipped** (145 assertions) — 0 failures.
- `vendor/bin/pint --dirty --format agent`: `{"result":"pass"}`.
