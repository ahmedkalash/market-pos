# Back-Office Document Lifecycle, Finalization & Rollback — Complete Architecture, Rules & Decision Log

> **Last Updated:** 2026-12-29
>
> **Purpose:** This document is the **single source of truth** for the **Back-Office Document Lifecycle, Finalization & Rollback Architecture** across all 4 document types (`SaleInvoice`, `SaleReturnInvoice`, `PurchaseInvoice`, `PurchaseReturn`) and their 16 Filament surfaces (Table, View, Create, Edit). A developer reading only this document should understand how `FinalizeDocumentAction`, `SavesAndFinalizesDocument`, `HandlesDocumentOperationFailures`, `DocumentOperation`, and `FinalizableDocument` fit together, how exceptions/logging/notifications/rollbacks behave, how to onboard a future document type, and why every design decision was made.
>
> **Authority:** Consolidated from the `FinalizeActionRunner` Refactoring Plan (`AR-14`) and all 2026-12-29 post-review refinements, verified directly against the **live implemented codebase** (`154 passed / 2,027 assertions` across 9 targeted suites on 2026-12-27 + post-refinement runs on 2026-12-29).
>
> **Related Documentation:**
> - [`sale_invoice_pos_rules.md`](./sale_invoice_pos_rules.md) — Back-Office Sale Invoices and POS Terminal checkout/held carts.
> - [`sale_return_rules.md`](./sale_return_rules.md) — Sale Return refund math, quotas, and lifecycle.
> - [`cash_shift_rules.md`](./cash_shift_rules.md) — Cash Shift reconciliation & Force Close (`CashShiftsTable`, intentionally outside this architecture).
> - [`barcode_and_uom_rules.md`](./barcode_and_uom_rules.md) — Multi-tenant barcode scanning and UOM precision rules.
>
> **For Future Developers & Fresh AI Sessions:** Read **Part II (Historical Decision Log `FD-1`–`FD-16`)** before refactoring these classes, adding `\LogicException` to `catch` blocks, introducing a generic closure runner, pulling non-document actions (like Cash Shift Force Close) into this layer, or re-basing `BusinessLogicException`. Intentional decisions listed there are **not bugs** and must not be undone without explicit approval.

---

## Table of Contents

### Part I — Living Architecture & Operational Rules
1. [Scope, Entry Points & Explicit Boundaries](#1-scope-entry-points--explicit-boundaries)
2. [Core Architecture & Shared Primitives](#2-core-architecture--shared-primitives)
3. [Pattern A — `FinalizeDocumentAction` (Table & View Finalize Button)](#3-pattern-a--finalizedocumentaction-table--view-finalize-button)
4. [Pattern B — `SavesAndFinalizesDocument` (Create & Edit Page Lifecycle)](#4-pattern-b--savesandfinalizesdocument-create--edit-page-lifecycle)
5. [Exception Handling, Rollback, Structured Logging & Notification Contract](#5-exception-handling-rollback-structured-logging--notification-contract)
6. [Translation Contract, Formatting (`pint.json`) & Onboarding a New Document Type](#6-translation-contract-formatting-pintjson--onboarding-a-new-document-type)
7. [Application File Map & PHPUnit Test Suite Coverage](#7-application-file-map--phpunit-test-suite-coverage)

### Part II — Historical Decision Log (`FD-1` to `FD-13`)
8. [Historical Decision Log (Proposed Options, Decisions & Rejected Alternatives)](#8-historical-decision-log-fd-1-to-fd-13)

---

## Part I — Living Architecture & Operational Rules

## 1. Scope, Entry Points & Explicit Boundaries

This architecture governs **24 operational sites across 16 Filament files** covering 4 document models:

| Document Type | Model | Table (Pattern A) | View Page (Pattern A) | Create Page (Pattern B) | Edit Page (Pattern B) | Translation File |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **Sale Invoice** | `SaleInvoice` | `SaleInvoicesTable` | `ViewSaleInvoice` | `CreateSaleInvoice` | `EditSaleInvoice` | `sale_invoice` |
| **Sale Return** | `SaleReturnInvoice` | `SaleReturnInvoicesTable` | `ViewSaleReturnInvoice` | `CreateSaleReturnInvoice` | `EditSaleReturnInvoice` | `sale_return` |
| **Purchase Invoice** | `PurchaseInvoice` | `PurchaseInvoicesTable` | `ViewPurchaseInvoice` | `CreatePurchaseInvoice` | `EditPurchaseInvoice` | `purchase_invoice` |
| **Purchase Return** | `PurchaseReturn` | `PurchaseReturnsTable` | `ViewPurchaseReturn` | `CreatePurchaseReturn` | `EditPurchaseReturn` | `purchase_return` |

### Two Distinct Workflows (Never Conflate Them)
- **Pattern A — Finalize an existing Draft document (`FinalizeDocumentAction`):** 8 call sites (4 Tables + 4 View pages). Runs only `DocumentOperation::Finalize`.
- **Pattern B — Save a document, recalculate totals, and optionally finalize (`SavesAndFinalizesDocument`):** 16 call sites (8 recalculate + 8 optional finalize across 4 Create + 4 Edit pages). The **code structure itself** names the operation (`recalculateDraftDocument()` vs. `finalizeDocumentIfRequested()`), never a freeform string parameter.

### Explicitly Out of Scope (Do NOT Pull Into This Layer)
The following remain deliberately separate because they are **not** back-office document workflows (see **`FD-2`**):
- **`CashShiftsTable::makeForceCloseAction()`** — Manager cash-shift force close.
- **`HeaderCashShiftSwitcher`** — Global Filament header Livewire widget for own-shift operations.
- **`PosTerminal` (`InteractsWithPosExecution::runPosAction()` / `runPosRpc()`)** — POS checkout/hold/draft RPC & audio feedback runners (which still use `pos.unexpected_error`).

---

## 2. Core Architecture & Shared Primitives

```mermaid
flowchart TD
    subgraph Shared["Shared Internals"]
        T["HandlesDocumentOperationFailures (trait)"]
        E["DocumentOperation enum: Recalculate, Finalize"]
        I["FinalizableDocument (interface)"]
    end
    A["FinalizeDocumentAction (Filament Action)"] --> T
    P["SavesAndFinalizesDocument (page trait)"] --> T
    T --> E
    T --> I
    A -.used by.-> TV["4 Tables + 4 View pages"]
    P -.used by.-> CE["4 Create + 4 Edit pages"]
    M["SaleInvoice, SaleReturnInvoice, PurchaseInvoice, PurchaseReturn"] -.implement.-> I
```

### 2.1 `App\Enums\DocumentOperation` (`app/Enums/DocumentOperation.php`)

```php
enum DocumentOperation: string
{
    case Recalculate = 'recalculate';
    case Finalize = 'finalize';
}
```

- Replaces the legacy freeform `string $operation = 'Finalize'` parameter and fragile `$logContextPrefix` concatenation (e.g., `'Sale Invoice Edit &'`).
- Used strictly as a structured log/context value (`'operation' => 'recalculate' | 'finalize'`). Not stored in a database column, though its backing strings are contract-tested in `DocumentOperationTest` so log queries never break silently.

### 2.2 `App\Contracts\FinalizableDocument` (`app/Contracts/FinalizableDocument.php`)

```php
interface FinalizableDocument
{
    public function isDraft(): bool;

    public function isFinalized(): bool;
}
```

- Implemented by `SaleInvoice`, `SaleReturnInvoice`, `PurchaseInvoice`, and `PurchaseReturn` (all 4 already defined both methods with exact `bool` return types).
- Kept decoupled from Eloquent on purpose; consumers that also call Eloquent methods (`getKey()`, `getAttribute()`) declare the native PHP 8.1+ intersection type **`FinalizableDocument & Model`** (`FD-5`), giving both strict runtime enforcement and full IDE/static-analysis autocomplete without PHPDoc drift.

### 2.3 Panel Transaction Dependency
`CompanyPanelProvider` enables `->databaseTransactions()` globally across Filament panel requests (`app/Providers/Filament/CompanyPanelProvider.php`). `HandlesDocumentOperationFailures` does **not** start its own `DB::transaction()` — it bridges failures into Filament's outer transaction by throwing `(new Halt)->rollBackDatabaseTransaction(true)`.

---

## 3. Pattern A — `FinalizeDocumentAction` (Table & View Finalize Button)

`App\Filament\Actions\FinalizeDocumentAction` extends `Filament\Actions\Action` (modeled on Filament's native `DeleteAction`), using `CanCustomizeProcess` and `HandlesDocumentOperationFailures`.

### 3.1 Built-in Defaults (`setUp()`)

| Setting | Default | Notes |
| :--- | :--- | :--- |
| Action name (`getDefaultName()`) | `'finalize'` | Preserves `callAction('finalize')` and `TestAction::make('finalize')` across tests. |
| Label | `__('app.finalize')` | Overridden per document where needed. |
| Icon | `Heroicon::OutlinedCheckBadge` | Unified across both View pages and Tables (previously mixed `check-badge` / `check-circle`). |
| Color | `'success'` | Consistent finalize button semantics. |
| Confirmation | `->requiresConfirmation()` | Required on every finalize trigger. |
| Visibility | `fn (FinalizableDocument $record): bool => $record->isDraft()` | Unified across Tables & Views (all 4 status enums have only `Draft` / `Finalized`). |
| Success notification title | `__('app.finalized_successfully')` | Prevents silent finalizations if a future caller forgets `->successNotificationTitle()`. Opt out via `->successNotification(null)`. |
| Failure notification title | `__('app.operation_failed')` | Used as `$failureTitle` passed to `runDocumentOperation()`. |
| Origin (`documentOperationOrigin()`) | `$this->getLivewire()::class` | Automatic — replaces hand-written `'Sale Invoice Table'` strings. |

### 3.2 Action Execution Flow

```php
$this->action(function (FinalizableDocument & Model $record): void {
    // Guard upfront outside runDocumentOperation() so missing using() surfaces loudly
    // without exempting SPL LogicException subclasses (e.g. InvalidArgumentException) inside services.
    if ($this->using === null) {
        throw new LogicException('FinalizeDocumentAction requires using().');
    }

    $this->runDocumentOperation(
        operation: DocumentOperation::Finalize,
        document: $record,
        failureTitle: $this->getFailureNotificationTitle() ?? __('app.operation_failed'),
        callback: fn () => $this->process(null, ['record' => $record]),
    );

    $this->success();
});
```

- Calling `$this->success()` explicitly marks `ActionStatus::Success` (matching `DeleteAction`); Filament's `InteractsWithActions` then calls `sendSuccessNotification()` **only if** `action()` returned without throwing `Halt`.

### 3.3 Canonical Usage Examples

**Table Action (`SaleInvoicesTable.php`):**
```php
FinalizeDocumentAction::make()
    ->label(__('sale_invoice.finalize'))
    ->modalHeading(__('sale_invoice.finalize'))
    ->modalDescription(__('sale_invoice.finalize_confirmation'))
    ->successNotificationTitle(__('sale_invoice.finalize_success'))
    ->failureNotificationTitle(__('sale_invoice.finalize_failed'))
    ->authorize('finalize_sale_invoice')
    ->using(fn (SaleInvoice $record) => SaleInvoiceService::make()->finalize($record, SaleChannel::BackOffice, (int) Auth::id())),
```

**View Header Action (mandatory `$record->refresh()` rule):**
```php
->after(function (PurchaseInvoice $record): void {
    $record->refresh();
    $this->refreshFormData([
        'status',
        'finalized_at',
        'total_before_tax',
        'total_tax_amount',
        'total_amount',
    ]);
}),
```
> [!IMPORTANT]
> Always call **`$record->refresh()`** inside `->after(...)` on View pages before `$this->refreshFormData(...)`. Both `SaleInvoiceService` and `PurchaseInvoiceService` re-fetch records inside `DB::transaction()` via `lockForUpdate()`, so the Livewire component's in-memory `$record` stays `'draft'` unless refreshed. (Missing `$record->refresh()` was a real pre-existing bug on `ViewPurchaseInvoice` and `ViewPurchaseReturn`, caught and fixed by `FinalizeDocumentActionTest` — see **`FD-12`**.) Filament skips `->after()` completely when `Halt` is thrown.

---

## 4. Pattern B — `SavesAndFinalizesDocument` (Create & Edit Page Lifecycle)

`App\Filament\Concerns\SavesAndFinalizesDocument` uses `HandlesDocumentOperationFailures` and absorbs the former `ValidatesBeforeFinalizeConfirmation` trait. It owns the complete **save → recalculate → optional finalize** lifecycle on all 8 Create/Edit pages.

### 4.1 Trait Members

| Member | Visibility / Attribute | Responsibility |
| :--- | :--- | :--- |
| `$shouldFinalize` | `#[Locked] public bool = false` | Guards one-shot finalize intent across Create/Save triggers. Safe in a trait because `CreateRecord`/`EditRecord` do not declare it. |
| `validateFormBeforeFinalizeConfirmation()` | `protected` | Validates the page form inside `mountUsing()` *before* opening the confirmation modal so field errors show immediately behind the trigger instead of hidden under a modal backdrop. |
| `runWithFinalize(Closure $callback)` | `protected` | Sets `$this->shouldFinalize = true`, invokes `$callback()` inside `try / finally`, and **always** resets `$this->shouldFinalize = false` — even if validation or `Halt` throws (`AR-7`). |
| `recalculateDraftDocument()` | `protected` | Runs `$this->recalculateDocumentTotals($document)` inside `runDocumentOperation(DocumentOperation::Recalculate, ...)` with failure title `__("{$file}.recalculate_failed")`. |
| `finalizeDocumentIfRequested()` | `protected` | Returns early if `! $this->shouldFinalize`; resets flag → `$this->authorize($this->finalizeDocumentPermission())` → runs `runDocumentOperation(DocumentOperation::Finalize, ..., callback: fn () => $this->finalizeDocument($document))` → sends `Notification::make()->success()->title(__("{$file}.finalize_success"))->send()` **after** `runDocumentOperation()` returns. |
| `beforeDocumentOperationRollback()` | `protected` | Executes *before* `Halt` triggers Filament's rollback. Automatically clears `$this->record = null` when `$this instanceof CreateRecord` (`rules-1.md`), eliminating manual `$clearRecord` closures on Create pages. |
| `documentOperationOrigin()` | `protected` | Returns `static::class`. |

### 4.2 Per-Page Abstract Contract (4 Methods)

Every Create/Edit page using `SavesAndFinalizesDocument` keeps its Filament lifecycle hook (`afterCreate()` / `afterSave()`) explicitly visible and implements 4 small methods:

```php
protected function afterCreate(): void
{
    $this->recalculateDraftDocument();
    $this->finalizeDocumentIfRequested();
}

protected function recalculateDocumentTotals(Model $document): void { /* ... */ }
protected function finalizeDocument(Model $document): void { /* ... */ }
protected function finalizeDocumentPermission(): string { return 'finalize_sale_invoice'; }
protected function documentTranslationFile(): string { return 'sale_invoice'; }
```

- **`EditSaleInvoice::afterSave()` nuance:** Explicitly calls `$this->refreshFormData(['subtotal', 'extra_items_total', 'total_amount', 'total_before_tax', 'total_tax_amount']);` **between** `recalculateDraftDocument()` and `finalizeDocumentIfRequested()`, preserving server-computed totals in the form if the draft is edited or finalized.
- **Atomic "Create & Finalize" / "Save & Finalize" (`FD-3`):** If finalization fails (e.g., no open shift, insufficient stock, unexpected exception), the **entire** Create/Save rolls back — no orphan Draft row is persisted on Create, and edits revert on Edit. Users who want to keep a draft use the dedicated **Save as Draft** button.
- **Deliberately left on each page:** trigger button definitions (`createAndFinalize` / Edit `finalize` with their labels, modal copy, and `authorize([...])` arrays), `afterValidate()`, `mutateFormData*()`, `mount()` finalized-record guards, and `#[On('cash-shift-updated')]` listeners.

---

## 5. Exception Handling, Rollback, Structured Logging & Notification Contract

All failure notifications and rollback halts for Pattern A and Pattern B flow through **one single method**: `HandlesDocumentOperationFailures::runDocumentOperation()` and its private `haltDocumentOperationWithFailure()`.

*(The only danger notifications outside this trait are pre-save form validation checks that run before any document operation starts: `validateFormBeforeFinalizeConfirmation()` and each page's `afterValidate()` for empty items/extras.)*

### 5.1 Execution & Error-Handling Matrix

| Outcome inside `$callback()` | Logging / Reporting | User Notification | Hook & Flow Control |
| :--- | :--- | :--- | :--- |
| **Success** | None | Handled **outside** `runDocumentOperation()` (`$this->success()` on Action; `Notification::make()->success()->send()` in `SavesAndFinalizesDocument`). | Normal return (Filament commits transaction and runs `->after()` on Actions). |
| **`BusinessLogicException`** | `Log::warning('Document operation rejected', array_merge($e->context(), $baseContext, ['exception' => $e::class, 'message' => $e->getMessage()]))` *(not passed to `report()` per `bootstrap/app.php`)* | Danger toast: `title = $failureTitle`, `body = $e->getMessage()` | Calls `beforeDocumentOperationRollback()`, then throws `(new Halt)->rollBackDatabaseTransaction(true)`. |
| **`Halt \| Cancel \| AuthorizationException`** | None | None | Re-thrown untouched so Filament flow control (custom rollback flags / cancel) and Laravel 403 handling are never masked or logged as crashes. |
| **Any other `Throwable`** (including SPL `\LogicException` subclasses like `InvalidArgumentException` inside services) | `Context::add($baseContext)` → `report($e)` (**single log entry**, no duplicate `Log::error`; `bootstrap/app.php` already adds tenant/user context, and `Context` is request-scoped / Octane-safe) | Danger toast: `title = $failureTitle`, `body = __('app.unexpected_error')` (internal details masked) | Calls `beforeDocumentOperationRollback()`, then throws `(new Halt)->rollBackDatabaseTransaction(true)`. |

### 5.2 Structured `$baseContext` & Precedence Rule
`$baseContext` always contains: `operation`, `document_type`, `document_id`, `company_id`, `store_id`, `user_id`, `origin`.

Because `array_merge($e->context(), $baseContext, ['exception' => ..., 'message' => ...])` puts `$baseContext` **after** `$e->context()`, custom exception context keys (e.g., `variant_id`, `requested`, `available`) are preserved while core telemetry keys (`document_id`, `operation`, `origin`, `company_id`, `store_id`, `user_id`) **cannot be spoofed or overwritten**.

### 5.3 Timing Invariant for `beforeDocumentOperationRollback()`
`beforeDocumentOperationRollback()` runs **immediately before** `throw (new Halt)->rollBackDatabaseTransaction(true)` — the database transaction is **still open** at that moment. Only safe **in-memory** cleanup (like `$this->record = null;` on `CreateRecord`) belongs in this hook. Never assume DB rows have already rolled back or run queries expecting rolled-back state inside it (`FD-9`).

### 5.4 PhpStorm Static-Analysis Note (`PhpRedundantCatchClauseInspection`)
In `HandlesDocumentOperationFailures::runDocumentOperation()`, PhpStorm may gray out `BusinessLogicException`, `Halt`, and `Cancel` with *"Exception '...' is never thrown in the corresponding try block."*
- **Why:** PHP and PHPDoc have **no syntax** to declare `@throws` on a `Closure` parameter (`Closure(): mixed`). Because `BusinessLogicException`, `Halt`, and `Cancel` extend `\Exception` directly (treated as *checked* by PhpStorm), PhpStorm cannot see that `$callback()` throws them at runtime. `AuthorizationException` and `Throwable` aren't grayed out because PhpStorm treats them as *unchecked* (via default config / Laravel Idea).
- **Not a bug:** All catch branches are runtime-verified by `FinalizeDocumentActionTest` and `SavesAndFinalizesDocumentTest`.
- **Optional IDE silencing:** Add `App\Exceptions\BusinessLogicException`, `Filament\Support\Exceptions\Halt`, and `Filament\Support\Exceptions\Cancel` to **Settings → PHP → Analysis → Unchecked Exceptions** (zero code comments required).

---

## 6. Translation Contract, Formatting (`pint.json`) & Onboarding a New Document Type

### 6.1 Required Translation Keys

| File | Keys | Purpose |
| :--- | :--- | :--- |
| `lang/{en,ar}/app.php` | `operation_failed`, `unexpected_error`, `finalized_successfully` | Shared fallbacks for `FinalizeDocumentAction` and `HandlesDocumentOperationFailures`. (`pos.unexpected_error` stays reserved for POS.) |
| `lang/{en,ar}/{doc}.php` | `recalculate_failed`, `finalize_failed`, `finalize_success` | Resolved dynamically by `SavesAndFinalizesDocument` via `documentTranslationFile()`. All 4 resource lang files (`sale_invoice`, `sale_return`, `purchase_invoice`, `purchase_return`) are normalized to `finalize_success` (verified by `test_translation_contract_resolves_required_keys_in_en_and_ar`). |

### 6.2 Project Formatter (`pint.json`)
`pint.json` uses the `laravel` preset with `"types_spaces": { "space": "single" }`, so union and intersection types consistently format with single spaces (`FinalizableDocument & Model`, `Halt | Cancel | AuthorizationException`, matching Filament's own style).

### 6.3 Checklist: Adding a New Finalizable Document Type (e.g. Stock Transfer)
1. Implement `App\Contracts\FinalizableDocument` (`isDraft(): bool`, `isFinalized(): bool`) on the Eloquent model.
2. Add `recalculate_failed`, `finalize_failed`, and `finalize_success` to `lang/{en,ar}/{new_doc}.php`.
3. **Table & View:** Use `FinalizeDocumentAction::make()->authorize(...)->using(...)` (and add `$record->refresh();` inside `->after(...)` on the View page before `$this->refreshFormData(...)`). Override `successNotificationTitle` / `failureNotificationTitle` / modal copy as needed.
4. **Create & Edit pages:** `use SavesAndFinalizesDocument;`, call `$this->recalculateDraftDocument();` and `$this->finalizeDocumentIfRequested();` in `afterCreate()` / `afterSave()`, and implement the 4 abstract methods (`recalculateDocumentTotals`, `finalizeDocument`, `finalizeDocumentPermission`, `documentTranslationFile`). Do **not** re-declare `$shouldFinalize` or `$clearRecord`.
5. Add the new document type to `FinalizeDocumentActionTest` and `SavesAndFinalizesDocumentTest` data providers (and verify its translation keys in `en` and `ar`).

---

## 7. Application File Map & PHPUnit Test Suite Coverage

### 7.1 File Map

| Category | Files |
| :--- | :--- |
| **New Core Primitives** | `app/Enums/DocumentOperation.php`, `app/Contracts/FinalizableDocument.php`, `app/Filament/Concerns/HandlesDocumentOperationFailures.php`, `app/Filament/Actions/FinalizeDocumentAction.php`, `app/Filament/Concerns/SavesAndFinalizesDocument.php` |
| **Implementing Models** | `app/Models/SaleInvoice.php`, `app/Models/SaleReturnInvoice.php`, `app/Models/PurchaseInvoice.php`, `app/Models/PurchaseReturn.php` |
| **Pattern A Call Sites (8)** | `SaleInvoicesTable.php`, `SaleReturnInvoicesTable.php`, `PurchaseInvoicesTable.php`, `PurchaseReturnsTable.php`, `ViewSaleInvoice.php`, `ViewSaleReturnInvoice.php`, `ViewPurchaseInvoice.php`, `ViewPurchaseReturn.php` |
| **Pattern B Call Sites (8)** | `CreateSaleInvoice.php`, `EditSaleInvoice.php`, `CreateSaleReturnInvoice.php`, `EditSaleReturnInvoice.php`, `CreatePurchaseInvoice.php`, `EditPurchaseInvoice.php`, `CreatePurchaseReturn.php`, `EditPurchaseReturn.php` |
| **Translations & Config** | `lang/{en,ar}/app.php`, `lang/{en,ar}/sale_invoice.php`, `lang/{en,ar}/purchase_invoice.php`, `pint.json` |
| **Deleted Legacy Files** | `app/Support/FinalizeActionRunner.php`, `app/Filament/Concerns/ValidatesBeforeFinalizeConfirmation.php`, `tests/Unit/FinalizeActionRunnerTest.php` |

### 7.2 PHPUnit Test Suites & Verified Results

| Suite | Coverage |
| :--- | :--- |
| `tests/Unit/Enums/DocumentOperationTest.php` | Backing-value contract (`'recalculate'`, `'finalize'`) + explicit count tripwire message |
| `tests/Feature/Filament/FinalizeDocumentActionTest.php` | Data-provider over **4 types × {Table, View} × {en, ar}**: happy path + View refresh, real `BusinessLogicException` rollback/logging/skipped `after()`, base telemetry precedence over colliding `context()`, unexpected `Throwable` single `report()` + `Context` + masking, visibility/authorization (`view_any_*` + `view_*`), upfront `LogicException` on missing `using()`, `Halt`/`Cancel`/`AuthorizationException` pass-through, SPL `InvalidArgumentException` masking/rollback, default `app.operation_failed` & `app.finalized_successfully` titles (`en`/`ar` + `->successNotification(null)` opt-out) |
| `tests/Feature/Filament/SavesAndFinalizesDocumentTest.php` | Data-provider over **4 types × {Create, Edit} × {en, ar}**: Save as Draft, recalculate rejection + `CreateRecord` `$this->record = null` retry (no 404), atomic Create/Save & Finalize happy path & rejection, unexpected error single `report()` + masking, missing `finalize_*` permission (403 + rollback), `$shouldFinalize` `try/finally` reset on validation failure, EN/AR translation contract |
| **Updated Existing Suites** | `InvoiceExceptionRollbackUxTest.php`, `PurchaseFinalizeValidationTest.php`, `SaleInvoiceResourceTest.php`, `SaleReturnInvoiceResourceTest.php` (asserting new structured `'Document operation rejected'` warning logs, `Context` + `Exceptions::assertReported`, `app.unexpected_error`, and `finalize_success`) |

- **2026-12-27 (Full 9-suite run, including `BusinessLogicExceptionHandlerTest` & `DomainExceptionContractsTest`):** `154 passed (2,027 assertions)` (`344.33s`).
- **2026-12-29 (Post-refinement verification):** `SavesAndFinalizesDocumentTest` `51 passed (574 assertions)` (`135.65s`); `FinalizeDocumentActionTest --filter=default_` `2 passed (17 assertions)` (`22.06s`); `DocumentOperationTest` `1 passed (3 assertions)` (`0.15s`); full-repo `php vendor/bin/pint --format agent` exit `0`.

---

## Part II — Historical Decision Log (`FD-1` to `FD-16`)

## 8. Historical Decision Log (`FD-1` to `FD-16`)

| ID | Topic | Proposed Options Evaluated | Chosen Decision | Rejected Alternatives & Why |
| :--- | :--- | :--- | :--- | :--- |
| **FD-1** | **Replacing Generic `FinalizeActionRunner`** | (1) Rename to generic `FilamentActionRunner` with 6 params & explicit `$action` string; (2) Pure trait-only runner; (3) Generic runner with fixed structured log events; (4) Split into **2 domain-specific Filament components** (`FinalizeDocumentAction` + `SavesAndFinalizesDocument`) sharing `HandlesDocumentOperationFailures`. | **Option 4:** Domain-specific custom Action + page lifecycle trait, with shared failure internals and `DocumentOperation` enum. | **Options 1 & 3 (generic static runners):** Kept the root smell — accepting "any closure + description string" (e.g., `'Sale Invoice Edit &'`) and mixing `Recalculate` into a generic runner. **Option 2 (trait-only):** Filament v4 Table classes (`SaleInvoicesTable::configure()`) are static, not component instances, so a trait cannot serve Table actions directly. |
| **FD-2** | **Scope Boundary (Cash Shifts & POS)** | Pull `CashShiftsTable` Force Close, `HeaderCashShiftSwitcher`, and POS runners into the new runner vs. keep strictly to the 4 back-office document types. | **Keep strictly to the 4 document types** (Sale/Purchase Invoices & Returns). | **Pulling Cash Shift / POS actions in:** Those are not documents; unifying them under one abstraction would recreate the "super general" problem we just eliminated. |
| **FD-3** | **Atomic "Create & Finalize" / "Save & Finalize"** | Keep create/save + finalize atomic (rollback whole create/save on finalize failure) vs. persist the draft and only reject finalize. | **Keep atomic rollback** (form retains user input in Livewire). | **Persisting the draft on finalize failure:** Contradicts the button label **"Create & Finalize"**. Users who want a draft already have an explicit **Save as Draft** button. |
| **FD-4** | **Folders & Shared Contract (`D1`, `D2`)** | Place action in `app/Filament/Actions/` vs. `app/Filament/Helpers/`; introduce `App\Contracts\FinalizableDocument` (`app/Contracts/`) vs. duck-typed `Model`. | **Approved both new folders:** `app/Filament/Actions/FinalizeDocumentAction.php` and `app/Contracts/FinalizableDocument.php` implemented on all 4 models. | **`app/Filament/Helpers/`:** Misdescribes a Filament `Action` subclass (`Helpers/` is for input builders like `BarcodeScannerInput`). **Duck-typed `Model`:** Loses compile/static type checking for `isDraft()` and `isFinalized()`. |
| **FD-5** | **Intersection Type `FinalizableDocument & Model` & `pint.json`** | Keep native `FinalizableDocument & Model` vs. `FinalizableDocument` + `@param` PHPDoc vs. putting `getKey()`/`getAttribute()` on the interface; keep Pint `types_spaces: none` vs. add `pint.json` (`space: single`). | **Native `FinalizableDocument & Model`** + project `pint.json` (`preset: laravel`, `types_spaces: single`). | **PHPDoc-only `@param`:** Runtime only validates `FinalizableDocument`; a non-Eloquent implementation would fail later with `Call to undefined method getKey()`. **Coupling interface to Eloquent methods:** Pollutes a pure domain interface. **Default `types_spaces: none`:** Made `&` and `\|` cramped (`FinalizableDocument&Model`) compared to Filament's own readable style. |
| **FD-6** | **Single Unexpected-Error Reporting Path (`D3`)** | Keep `Log::error(...)` + `report($e)` vs. `Context::add($baseContext)` + `report($e)` only. | **`Context::add()` + `report($e)` only** (Octane-safe request-scoped context). | **`Log::error(...)` + `report($e)`:** Wrote **two** error entries to `laravel.log` for every crash, even though `bootstrap/app.php` already attaches `company_id`/`store_id`/`user_id` to `report()`. |
| **FD-7** | **Missing `using()` `LogicException` Guard** | Throw `LogicException` inside `runDocumentOperation()` + add `\LogicException` to pass-through `catch` vs. check `if ($this->using === null)` **before** calling `runDocumentOperation()`. | **Upfront `if ($this->using === null)` guard** in `FinalizeDocumentAction`. | **Re-throwing `\LogicException` inside `runDocumentOperation()`:** In PHP SPL, `InvalidArgumentException`, `DomainException`, `BadMethodCallException`, and `OutOfRangeException` all extend `\LogicException`. Re-throwing `\LogicException` would let accidental SPL bugs in services crash with raw 500s instead of rolling back & masking. |
| **FD-8** | **`Halt \| Cancel \| AuthorizationException` Pass-Through** | Let `catch (Throwable)` handle everything vs. explicitly re-throw `Halt \| Cancel \| AuthorizationException`. | **Explicit `catch (Halt \| Cancel \| AuthorizationException $e) { throw $e; }`** above `catch (Throwable)`. | **Catching them in `catch (Throwable)`:** Would log intentional Filament flow control or future in-callback 403 checks as unexpected server crashes, overwrite `Halt`'s rollback flag, and show `app.unexpected_error`. *(Note: services don't throw `AuthorizationException` today — this is a zero-cost defensive guard.)* |
| **FD-9** | **Accurate Trait & Hook Names** | Keep `SavesDraftDocument` / `afterDocumentOperationRolledBack()` vs. rename to match real behavior. | **Renamed** to **`SavesAndFinalizesDocument`** and **`beforeDocumentOperationRollback()`**. | **`SavesDraftDocument`:** Hid half its scope (finalization). **`afterDocumentOperationRolledBack()`:** Misleadingly implied the DB transaction was already rolled back, whereas `Halt` rolls it back *after* the hook returns. |
| **FD-10** | **Success Notification Outside `$callback`** | Keep `Notification::make()->success()->send()` inside `$callback` in `SavesAndFinalizesDocument` vs. move right after `runDocumentOperation()`. | **Moved immediately after `runDocumentOperation()`** (leaving `$callback` pure domain work). | **Inside `$callback`:** Legacy carry-over; risked a toast failure inside `catch (Throwable)` triggering a false `"finalize_failed"` rollback of an already-finalized document, and broke symmetry with `FinalizeDocumentAction::$this->success()`. |
| **FD-11** | **Default Success Title & Key Normalization (`D4`)** | Omit default `successNotificationTitle` on `FinalizeDocumentAction` vs. set `app.finalized_successfully`; 3 abstract title methods per page vs. single `documentTranslationFile()` + `finalized_success → finalize_success` rename. | **Default `app.finalized_successfully` (`en`/`ar`)** on `FinalizeDocumentAction` (opt-out via `->successNotification(null)`) + **`documentTranslationFile()`** convention with `finalized_success` renamed to `finalize_success` in `sale_invoice`/`purchase_invoice`. | **No default success title:** Future callers forgetting `->successNotificationTitle()` would finalize silently (inconsistent with `DeleteAction`). **3 abstract title methods per page:** Extra boilerplate across 8 pages solely to avoid normalizing 2 inconsistent translation keys. *(Unrelated `sale_return.finalized_successfully` was left untouched.)* |
| **FD-12** | **Mandatory `$record->refresh()` on View Pages** | Leave `ViewPurchaseInvoice` & `ViewPurchaseReturn` calling `$this->refreshFormData()` without `$record->refresh()` vs. refresh `$record` first. | **Added `$record->refresh();`** inside `->after(...)` on both Purchase View pages (matching Sale View pages). | **Omitting `$record->refresh()`:** Caught by `FinalizeDocumentActionTest` — because `PurchaseInvoiceService` re-fetches with `lockForUpdate()`, the View page's in-memory `$record` stayed stale (`data.status === 'draft'`) after successful finalization. |
| **FD-13** | **Tripwire Failure Message & Removing Legacy Tests (`D5`)** | Remove `assertCount()` from `DocumentOperationTest` vs. keep bare `assertCount()` vs. keep `assertCount()` with an explicit message; delete `FinalizeActionRunnerTest` after re-coverage. | **Keep `assertCount(2, ...)` with explicit message** explaining it's a reminder to lock new cases' backing strings; **delete `FinalizeActionRunnerTest`** (`D5`). | **Bare `assertCount()`:** Confuses future developers adding an enum case into hunting for count-dependent/reflection logic that doesn't exist. **Keeping `FinalizeActionRunnerTest`:** Contradicted removing `FinalizeActionRunner` once all 6 scenarios were re-covered in the new suites. |
| **FD-14** | **Draft Sequence Numbering & Accepted Gaps in v1.0 (`S11`)** | Two-stage numbering (draft placeholder on create → official sequence on finalize) vs. recycle deleted draft numbers vs. soft-void cancelled drafts vs. keep current behavior for v1.0 and defer to Phase 6 (Reports & Tax). | **Keep draft-creation `SequenceService::next()` for v1.0** and defer two-stage gap-free finalize-time numbering across all 4 document types (`SaleInvoice`, `SaleReturnInvoice`, `PurchaseInvoice`, `PurchaseReturn`) to **Phase 6 (Reports & Tax)**. | **Two-stage numbering right now:** Large blast radius across 4 services, unique constraints, held-cart print slips, and tests before tax compliance is in scope. **Number recycling:** Creates lock contention and audit confusion if slips were printed. **Soft-voiding discarded carts:** Pollutes tables/reports with abandoned carts. |
| **FD-15** | **3-Tier `BusinessLogicException` Hierarchy (`AR-3`, `1.5`)** | Keep `BusinessLogicException extends \RuntimeException` vs. re-base on `\Exception` with `: static` LSB factories, `asConflict()`/`isConflict()`, `withContext()`/`context()`, `dontReport`, and `422` `RpcResponse` rendering (and migrate `PurchaseInvoiceService` into `PurchaseInvoiceException`). | **Re-base `BusinessLogicException` on `\Exception`** with `: static` LSB factories, conflict/context helpers, `dontReport`, and `422` `RpcResponse` rendering; migrated `PurchaseInvoiceService` into `PurchaseInvoiceException`. | **Keeping `BusinessLogicException extends RuntimeException`:** Mixes expected localized domain rejections with infrastructure/PDO `RuntimeException`s so broad `catch (RuntimeException)` handlers risk swallowing DB/runtime failures or reporting domain rejections as 500s. **`self` in named factories:** Breaks LSB for subclasses. **`final` exceptions:** Premature while subclasses may still expand. |
| **FD-16** | **Cross-Store `$variant` Null Guards (`AR-13`)** | Rely on `(int) $variant->product->store_id` vs. guard `! $variant \|\| ! $variant->product` across `SaleInvoiceService` and `PurchaseInvoiceService`. | **Guard `! $variant \|\| ! $variant->product`** across `SaleInvoiceService` (`processLineItems()`, `finalizeReturn()`) and `PurchaseInvoiceService` (`finalize()`, `finalizeReturn()`), passing `(int) $item->product_variant_id`. | **Relying on `(int) $variant->product->store_id` without null checks:** Under `BelongsToStore`, store-level users receive `null` for cross-store variants, crashing with `ErrorException` instead of throwing localized `*variantWrongStore`. |
