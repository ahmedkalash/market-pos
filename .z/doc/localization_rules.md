# Localization & V1 Arabic-Only Mode — Domain Rules & Decision Log

> **Last Updated:** 2026-12-30
>
> **Purpose:** This document is the **single source of truth**, **historical context**, and **decision log** for:
> 1. The **Version 1 (MVP — Egypt) Arabic-Only Localization** architecture (`APP_BILINGUAL_ENABLED=false` + `lang_suffix()` lock + non-destructive English hiding).
> 2. The **shared `HasLocalizedName` Eloquent concern** across all 10 localized models.
> 3. The **multi-version localization roadmap** (**V1 Arabic-Only** → **V2 Bilingual AR/EN** → **V3 Global Multilingual + Search Engine**).
>
> **Authority:** Every schema column, migration filename, helper function, Filament guard, bug fix, and test result in this document has been verified directly against the **live implemented codebase**.
>
> **For Future Developers & Fresh AI Sessions:** Read Sections 1–3 before modifying localization, re-enabling English UI, or adding localized fields. Decisions `L1`–`L8` are **intentional product-owner decisions**, not bugs, and must not be altered without explicit approval.

---

## Table of Contents

1. [Background Context & Lessons Learned](#1-background-context--lessons-learned)
2. [Product Localization Roadmap (V1 → V2 → V3)](#2-product-localization-roadmap-v1--v2--v3)
3. [Decision Log (Approved & Rejected Decisions)](#3-decision-log-approved--rejected-decisions)
4. [Database Schema & Migration Contract](#4-database-schema--migration-contract)
5. [Runtime Invariants & `HasLocalizedName` Concern](#5-runtime-invariants--haslocalizedname-concern)
6. [V2 Re-Activation & V3 Evolution Guide](#6-v2-re-activation--v3-evolution-guide)
7. [Application Layer File Map & Verification Record](#7-application-layer-file-map--verification-record)

---

## 1. Background Context & Lessons Learned

### Why This Work Happened
Markt POS initially shipped with paired `*_ar` and `*_en` database columns (most `*_en` columns `NOT NULL`) and dual Arabic/English inputs on every form. For our **Version 1 (MVP — Egypt)** target market:
- Native Arabic-speaking shop owners and cashiers do not use English catalog names; forcing English inputs on every product, category, brand, store, unit, and registration slows onboarding and adds daily UX friction.
- Maintaining and visually QA-ing both RTL Arabic and LTR English interfaces on every new MVP feature imposes an unnecessary "bilingual tax" before market validation.
- At the same time, English DB columns, `lang/en/` translation files, and Filament form/table definitions were already written and should be **non-destructively preserved** for future V2/CodeCanyon/international expansion rather than deleted and rewritten later.

### Architectural Lesson Learned (Why We Rolled Back the First Attempt)
An earlier prototype implemented a full **V2 bilingual catalog engine** first (`companies.bilingual_catalog_enabled` toggle, a 338-line `LocalizedFilament` helper, `HasLocalizedAttributes` across 10 models, `COALESCE` SQL sorts across 25+ Filament resources, and ~2,000 lines of V2 cross-locale tests) and then layered a V1 freeze flag on top.
- **Result of first attempt:** 81 modified files (+3,790 / -522 lines), nested dual-flag ternaries, and premature complexity for features V1 does not ship.
- **Correction:** We rolled the working tree cleanly back to `HEAD` (`57d0457`) and rebuilt V1 directly around the codebase's existing central hook (`lang_suffix()` in `app/Helpers/main.php`).
- **Result of final clean implementation:** Minimal, surgical production edits (~180–230 lines), **0** new helper classes, **0** new DB columns, **0** nested dual-flag ternaries, and 25+ invoice/return/shift/shipping resources required **zero edits** because `lang_suffix()` automatically resolves to `*_ar` everywhere.

---

## 2. Product Localization Roadmap (V1 → V2 → V3)

| Version | Target Scope | Architecture | Current Status |
|---|---|---|---|
| **Version 1 (MVP — Egypt)** | **Arabic-only** UI, onboarding, catalog, POS, receipts, and notifications. English fields, table columns, and language switchers are hidden non-destructively. | `APP_BILINGUAL_ENABLED=false` (`is_bilingual_enabled()`), `lang_suffix()` locked to `'_ar'`, `*_en` DB columns nullable, `->visible(static fn (): bool => is_bilingual_enabled())` on English/locale UI, shared `HasLocalizedName` trait. | **Implemented & Verified** |
| **Version 2 (Post-MVP — MENA / CodeCanyon)** | **Bilingual (Arabic + English)** UI & catalog with configurable primary/secondary language (`ar`/`en`), dynamic primary-required validation, stacked bilingual table columns, and full English LTR QA. | Flip `APP_BILINGUAL_ENABLED=true` as the starting point, build dedicated V2 primary/secondary UX (e.g., per-company bilingual catalog toggle & stacked table display), and QA `lang/en/` + LTR thermal receipts. | **Out of Scope for V1** *(tracked in `.z/Out of Scope for v1.md`)* |
| **Version 3 (Global / Enterprise)** | **Full Multilingual (any N arbitrary languages)** — e.g., French, Turkish, Urdu, 3+ languages per product — with multi-language search & Arabic normalization (`أ/إ/ا`, `ة/ه`). | Move storage behind `HasLocalizedName` from fixed `*_ar`/`*_en` columns to JSON (`spatie/laravel-translatable` or native MySQL JSON) or a dedicated translations table, paired with **Laravel Scout** (Meilisearch / Typesense). | **Out of Scope for V1** *(tracked in `.z/Out of Scope for v1.md`)* |

> **Architect Note on V2 vs. V3:** Fixed `*_ar` / `*_en` columns cleanly power **V2 (Arabic + English)**. Supporting *any arbitrary pair of languages* (e.g., French + Turkish) is structurally the same storage problem as **V3 (N languages)** and intentionally belongs in V3 rather than complicating V1/V2.

---

## 3. Decision Log (Approved & Rejected Decisions)

> Do **not** revert or "fix" any item below without explicit product-owner approval.

### Approved Decisions (`L1`–`L8`)

| ID | Area | Decision | Rationale |
|---|---|---|---|
| **L1** | Single Central Flag | Introduce one config flag `config('app.bilingual_enabled', false)` (`APP_BILINGUAL_ENABLED=false`) exposed via `is_bilingual_enabled(): bool` in [main.php](file:///d:/Herd/markt_pos/app/Helpers/main.php). | Single source of truth across Blade, Filament, Services, Models, and Notifications. Eliminates dual-flag spaghetti and keeps V2 tests runnable with a 1-line config toggle. |
| **L2** | Central `lang_suffix()` Lock | `lang_suffix(?string $path = null)` returns `($path ?? '').'_ar'` whenever `! is_bilingual_enabled()`, else `($path ?? '').'_'.app()->getLocale()`. | Automatically locks all 25+ Filament resources, selects, tables, POS queries, and thermal receipts to `*_ar` with **zero edits** to those files. |
| **L3** | Defense-in-Depth Runtime Locale Lock | Lock all 4 runtime locale entry points when `! is_bilingual_enabled()`: (1) [AppServiceProvider.php](file:///d:/Herd/markt_pos/app/Providers/AppServiceProvider.php) (`LanguageSwitch` `locales(['ar'])`, `visible(false)`, `userPreferredLocale`, plus `Filament::serving()` forcing `app()->setLocale('ar')` & `Carbon::setLocale('ar_EG')`); (2) [LocaleService.php](file:///d:/Herd/markt_pos/app/Services/LocaleService.php) (`validated()`, `resolveLocale()`, `getCurrentFullLocale()`, `getCurrentLocale()`); (3) [Store.php](file:///d:/Herd/markt_pos/app/Models/Store.php) (`getResolvedLocale()`); (4) [ManagesPosStoreAndCatalog.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/ManagesPosStoreAndCatalog.php) (`switchLocale()` early return) + hidden POS Blade button. | Prevents `?locale=en`, `Accept-Language: en-US`, stale `session('locale')`/`full_locale`/`filament_language_switch_locale` cookies, `APP_LOCALE=en`, or direct Livewire calls from flipping Filament panels or thermal receipts to English/LTR. *(Note: `Filament::serving()` specifically closes a vendor gap where `SwitchLanguageLocale` falls back to `config('app.locale')` on rejected locales.)* |
| **L4** | Nullable `*_en` Columns (Zero New DB Columns) | Ship 1 idempotent migration (`2026_12_30_042536_make_english_localized_columns_nullable.php`) making all 11 tenant `*_en` columns nullable, with a zero-`NULL` check in `down()`. Do **not** add `companies.bilingual_catalog_enabled` in V1. | Keeps V1 records cleanly untranslated (`*_en = NULL`) so V2 can accurately query `WHERE name_en IS NULL`, while preventing MySQL `Warning 1265 Data truncated` during rollbacks on databases containing `NULL` rows. |
| **L5** | Non-Destructive UI Hiding (`->visible`) | Keep all existing `*_en` inputs/columns and `locale` selects in code; hide them in V1 using Octane-safe `->visible(static fn (): bool => is_bilingual_enabled())` (and `->required(static fn (): bool => is_bilingual_enabled())`), paired with clean single-language Arabic labels (`الاسم`, `الوصف`, `اسم الشركة`, `الاختصار`) and single-column V1 layout adjustments (`ProductForm`, `ProductCategoryForm`, `VariantsRelationManager`). | Avoids both code rot from commented-out blocks and destructive rewrites when V2 begins. |
| **L6** | Store Localization Tab (`Choice A`) | Hide the entire `Localization` tab in [StoreSchema.php](file:///d:/Herd/markt_pos/app/Filament/Resources/Stores/Schemas/StoreSchema.php) when `! is_bilingual_enabled()`. | With `Select::make('locale')` hidden in V1, the tab only held a single disabled `timezone` (`Africa/Cairo`) select. Hiding it avoids a near-empty read-only tab (`stores.timezone` and `stores.locale` retain their DB defaults `'Africa/Cairo'` and `'ar'`). |
| **L7** | Shared `HasLocalizedName` Concern | Extract the duplicated localized `name` accessor into [HasLocalizedName.php](file:///d:/Herd/markt_pos/app/Models/Concerns/HasLocalizedName.php) (`protected function name(): Attribute` resolving `$this->{lang_suffix('name')} ?? $this->name_ar ?? $this->name_en ?? ''`) and apply it to all 10 `name_ar`/`name_en` models (`Company`, `Store`, `ProductCategory`, `UnitOfMeasure`, `Product`, `ProductVariant`, `Brand`, `Attribute`, `TaxClass`, `Plan`). Replace direct `$variant->name()` method calls with `$variant->name`. | Removes 5 duplicated accessors, prevents `TypeError` or blank labels when flipping `APP_BILINGUAL_ENABLED=true` on V1 rows (`name_en = NULL`), avoids `App\Models\Attribute` vs. `Casts\Attribute` collision, and provides the clean model-level seam for V3 JSON/multilingual storage. |
| **L8** | Pre-Existing Bug Fixes & Safe Registration | Fix real bugs exposed by Arabic-only / nullable `*_en`: (a) `RegisterCompany` `filled()` check + 240-char slug cap (prevents SQL 1406 overflow on long Arabic names) + `'company'` fallback; (b) `VariantsRelationManager` inline `Attribute::create()` missing `store_id` (SQL 1364 for company admins), blank-string sanitization, and null-safe variant subtitle; (c) `InvoiceExtraItemPresetsTable` & `InventoryMovementResource` `store.name` SQL crashes + null-safe variant subtitle; (d) `UserForm`, `UsersTable`, `InventoryMovementResource` hardcoded `'name_en'` → `lang_suffix('name')` + dual `searchable(['name_en', 'name_ar'])`; (e) `NotifyLowStock` pure Arabic in V1; (f) grouped `whereNameLike()` on `Product` & `ProductVariant`. | Guarantees zero runtime crashes, zero tenant-scope `OR` leaks, and clean Arabic rendering across every resource and notification. |

### Rejected Options (And Why)

| Rejected Option | Why It Was Rejected |
|---|---|
| **Premature V2 Engine + V1 Freeze Layer** *(First Attempt — Rolled Back)* | Touched 81 files (+3,790 lines), added `bilingual_catalog_enabled` DB column, 338-line `LocalizedFilament`, and nested dual-flag ternaries for features V1 does not ship. Violated simplicity and maintainability. |
| **Zero-Migration Auto-Mirror (`name_ar` → `name_en` on Save)** *(Option 2 — Naive)* | Permanently pollutes `name_en` with Arabic text, destroys the ability to identify untranslated V1 records in V2 (`WHERE name_en IS NULL`), and causes duplicated strings (`"بيبسي / بيبسي"`) in bilingual notifications/exports. |
| **Hard-Delete English UI, Columns & Switchers** *(Option 3 — Destructive)* | Forces deleting/rewriting ~17 existing V2 locale tests and requires re-implementing every English input, column, and language switcher from scratch in V2. |

---

## 4. Database Schema & Migration Contract

Migration: [`database/migrations/2026_12_30_042536_make_english_localized_columns_nullable.php`](file:///d:/Herd/markt_pos/database/migrations/2026_12_30_042536_make_english_localized_columns_nullable.php)

| Table | Columns Altered to `nullable()` | Notes |
|---|---|---|
| `companies` | `name_en` | `name_ar` unchanged; `locale` defaults to `'ar'`. No `bilingual_catalog_enabled` column in V1. |
| `stores` | `name_en` | `name_ar` unchanged; `locale` defaults to `'ar'`, `timezone` defaults to `'Africa/Cairo'`. |
| `product_categories` | `name_en` | `description_en` & `description_ar` were already `text nullable=YES` from `2026_04_20_220450_create_product_categories_table.php`. |
| `products` | `name_en` | `description_en` & `description_ar` were already `text nullable=YES` from `2026_04_26_130558_create_products_table.php`. |
| `product_variants` | `name_en` | `VARCHAR(255)` nullable. |
| `brands` | `name_en` | `VARCHAR(255)` nullable. |
| `attributes` | `name_en` | `VARCHAR(255)` nullable. |
| `attribute_values` | `value_en` | `VARCHAR(255)` nullable. |
| `units_of_measure` | `name_en`, `abbreviation_en` | Both `VARCHAR(255)` nullable. |
| `tax_classes` | `name_en` | `VARCHAR(255)` nullable. |

- **Untouched:** `plans` (system table always populated in both languages).
- **Safe Rollback (`down()`):** Checks `DB::table($table)->whereNull($col)->doesntExist()` per column before reverting to `NOT NULL` (verified against real MySQL via `EnglishNullableMigrationRollbackTest`).
- **Dev DB Recovery Note:** Prior to running the new migration on `market_pos`, the stale row `2026_12_30_004804_make_localized_columns_nullable_and_add_bilingual_catalog_to_companies` from the rolled-back first attempt was removed from `migrations` with zero data modified.

---

## 5. Runtime Invariants & `HasLocalizedName` Concern

1. **Octane Safety:** All Filament visibility, requirement, label, helper, and `Filament::serving()` closures use `static fn` / `static function` and read `is_bilingual_enabled()` per request (no mutable `static` caches).
2. **`HasLocalizedName` Contract ([`HasLocalizedName.php`](file:///d:/Herd/markt_pos/app/Models/Concerns/HasLocalizedName.php)):**
   - Resolves `$this->{lang_suffix('name')} ?? $this->name_ar ?? $this->name_en ?? ''` as a guaranteed `string`.
   - Used by all 10 localized models: `Company`, `Store`, `ProductCategory`, `UnitOfMeasure`, `Product`, `ProductVariant`, `Brand`, `Attribute`, `TaxClass`, `Plan`.
   - Always access as property `$model->name` (never `$variant->name()`).
3. **Search Compatibility:** Existing `->searchable(['name_en', 'name_ar'])` and grouped `whereNameLike()` continue to work with SQL `NULL` values (`NULL LIKE '%term%'` is `UNKNOWN`, and `UNKNOWN OR TRUE` evaluates to `TRUE`).
4. **Translation Hygiene:** All UI copy remains behind `__('...')` translation keys; `lang/en/` stays intact and dormant while V1 actively focuses on `lang/ar/`. Four locale-neutral single-language keys were added (`app.description`, `app.company_name`, `unit_of_measure.abbreviation`, `unit_of_measure.abbreviation_helper`).

---

## 6. V2 Re-Activation & V3 Evolution Guide

### Moving to V2 (Bilingual Arabic + English)
1. Set `APP_BILINGUAL_ENABLED=true` in `.env` — immediately un-hides `LanguageSwitch`, POS language switcher, `CompanySettingsPage`/`StoreSchema` `locale` selectors, Store `Localization` tab, and all `*_en` form inputs and table columns.
2. Identify untranslated V1 catalog records cleanly via `WHERE name_en IS NULL`.
3. Add V2-specific UX enhancements (optional per-company bilingual toggle, optional secondary English fields with `NULL` dehydration, consolidated stacked table columns) and perform full English LTR visual QA (including thermal receipts).

### Moving to V3 (Global Multilingual — Any N Languages)
1. Because models already expose `$model->name` via `HasLocalizedName`, migrate underlying storage from fixed `*_ar`/`*_en` columns to JSON (`{"ar": "...", "en": "...", "fr": "..."}`) or a dedicated translations table behind the same model contract.
2. Introduce **Laravel Scout** (Meilisearch or Typesense) for scalable multi-language full-text search, typo tolerance, and Arabic character normalization (`أ/إ/ا`, `ة/ه`).

---

## 7. Application Layer File Map & Verification Record

### Key Modified & Added Files
- **Config & Helpers:** [config/app.php](file:///d:/Herd/markt_pos/config/app.php), [.env.example](file:///d:/Herd/markt_pos/.env.example), [app/Helpers/main.php](file:///d:/Herd/markt_pos/app/Helpers/main.php)
- **Locale & Panel Locks:** [AppServiceProvider.php](file:///d:/Herd/markt_pos/app/Providers/AppServiceProvider.php), [LocaleService.php](file:///d:/Herd/markt_pos/app/Services/LocaleService.php), [ManagesPosStoreAndCatalog.php](file:///d:/Herd/markt_pos/app/Filament/Concerns/PosTerminal/ManagesPosStoreAndCatalog.php), [pos-terminal.blade.php](file:///d:/Herd/markt_pos/resources/views/filament/pages/pos-terminal.blade.php)
- **Migration:** [2026_12_30_042536_make_english_localized_columns_nullable.php](file:///d:/Herd/markt_pos/database/migrations/2026_12_30_042536_make_english_localized_columns_nullable.php)
- **Shared Concern & 10 Models:** [HasLocalizedName.php](file:///d:/Herd/markt_pos/app/Models/Concerns/HasLocalizedName.php), `Company`, `Store`, `ProductCategory`, `UnitOfMeasure`, `Product`, `ProductVariant`, `Brand`, `Attribute`, `TaxClass`, `Plan`
- **Filament Forms, Tables, Services & Notifications:** `RegisterCompany`, `CompanySettingsPage`, `StoreSchema`, `StoresTable`, `ProductForm`, `VariantsRelationManager`, `ProductCategoryForm`, `ProductCategoriesTable`, `BrandResource`, `AttributeResource`, `UnitOfMeasureForm`, `UnitOfMeasuresTable`, `UserForm`, `UsersTable`, `InventoryMovementResource`, `InvoiceExtraItemPresetsTable`, `SaleInvoiceForm`, `PosCheckoutService`, `NotifyLowStock`
- **Translations:** `lang/{ar,en}/app.php`, `lang/{ar,en}/unit_of_measure.php`
- **New Tests:**
  - [V1ArabicOnlyTest.php](file:///d:/Herd/markt_pos/tests/Feature/Localization/V1ArabicOnlyTest.php)
  - [EnglishNullableMigrationRollbackTest.php](file:///d:/Herd/markt_pos/tests/Feature/Localization/EnglishNullableMigrationRollbackTest.php)
  - [HasLocalizedNameTest.php](file:///d:/Herd/markt_pos/tests/Unit/Models/Concerns/HasLocalizedNameTest.php)
- **Existing V2 Tests Preserved (1-line `config()->set('app.bilingual_enabled', true)`):** 17 existing English-locale test files + `StoreSettingsTest` updated for V1 `StoreSchema`.

### Verification Record
- **Code Style:** `vendor/bin/pint --dirty --format agent` → `pass`.
- **Full Parallel PHPUnit Suite (post-V1 implementation):** `php artisan test --parallel --processes=12 --compact` → **769 tests, 7,563 assertions, 0 errors, 0 failures, 1 skipped** (pre-existing `@todo` skip in `StoreSettingsTest`).
- **Targeted Suite (post-`HasLocalizedName` extraction):** `HasLocalizedNameTest`, `V1ArabicOnlyTest`, `PosTerminalHeldCartsTest`, `SaleInvoiceResourceTest`, `SaleInvoiceDiscountTest` → **88 passed (884 assertions), 0 failures**.
- **Read-Only Live Browser QA (`https://markt_pos.test`, Store Manager session):**
  - **Passed:** `/app?locale=en` (locked to `<html dir="rtl" lang="ar">`, no topbar switcher), `/app/register` (single Arabic company name input), `/app/products` & `/app/products/1/edit` (1-column Arabic form, no English fields/subtitles), `/app/product-categories`, `/app/brands`, `/app/attributes`, `/app/unit-of-measures`, `/app/users`, `/app/inventory-movements`, `/app/invoice-extra-item-presets`, `/app/pos` (RTL, no globe language button), **0 application JS/HTTP errors**.
  - **Minor pre-existing polish noted (not yet changed):** `/app/product-categories/create` FileUpload renders English label `Image` (missing `->label(__('app.image'))`).
  - **Pending Owner-role visual QA:** `/app/company-settings-page`, `/app/stores` (`/create`), and cross-store Store columns/filters on `users` / `inventory-movements` / `invoice-extra-item-presets` (returned expected `403` under Store Manager session).
