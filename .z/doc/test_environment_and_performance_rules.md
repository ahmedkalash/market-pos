# Test Environment, Parallel Execution & Performance Optimization — Complete Documentation & Decision Log

> **Last Updated:** 2026-12-29
>
> **Purpose:** This document is the **single source of truth** for how the PHPUnit test environment works in `markt_pos`, how to run tests fast locally, how Laravel 12 parallel isolation works, how the `PosTerminal` test suite is organized, what local PHP / MariaDB / Windows Defender tuning is active, and why each optimization option was chosen, deferred, or rejected.
>
> **Authority:** Verified directly against the live codebase, Laravel 12 & ParaTest `v7.8.5` vendor internals, live MariaDB `10.4.32-MariaDB` `SHOW VARIABLES`, and full-suite parallel runs (`732 tests, 6,959 assertions, 1 skipped, 0 failures` — **`01:57.203`** warm / **`02:17.012`** cold).
>
> **Related Documentation:**
> - [`document_lifecycle_and_finalization_rules.md`](./document_lifecycle_and_finalization_rules.md) — Back-Office document lifecycle, finalization & rollback (`AR-14`).
> - [`sale_invoice_pos_rules.md`](./sale_invoice_pos_rules.md) — Back-Office Sale Invoices and POS Terminal checkout/held carts.
> - [`sale_return_rules.md`](./sale_return_rules.md) — Sale Return refund math, quotas, and lifecycle.
> - [`cash_shift_rules.md`](./cash_shift_rules.md) — Cash Shift reconciliation & Force Close rules.
> - [`barcode_and_uom_rules.md`](./barcode_and_uom_rules.md) — Multi-tenant barcode scanning and UOM precision rules.
> - [`pos_code_review_audit.md`](../pos_code_review_audit.md) — POS Core audit tracker & summarized Decision Log (`AR-1`–`AR-15`).
>
> **For Future Developers & Fresh AI Sessions:** Read **Part II (Historical Decision Log `TE-1`–`TE-10`)** before switching the test DB to SQLite `:memory:`, replacing `RefreshDatabase` with `DatabaseTransactions`, copying local `my.ini` durability settings to production, or re-consolidating `PosTerminal*Test.php` files. Intentional decisions listed there are **not bugs** and must not be undone without explicit approval.

---

## Table of Contents

### Part I — Living Test Environment Documentation & Operational Rules
1. [Test Environment & Configuration Architecture](#1-test-environment--configuration-architecture)
2. [Running Tests (Standard Commands & Practical Tips)](#2-running-tests-standard-commands--practical-tips)
3. [Laravel 12 Parallel Isolation & Database Reset Traits](#3-laravel-12-parallel-isolation--database-reset-traits)
4. [Modular `PosTerminal` Test Suite Structure](#4-modular-posterminal-test-suite-structure)
5. [Local Workstation Tuning Reference (Non-Git / Dev Machine Only)](#5-local-workstation-tuning-reference-non-git--dev-machine-only)
6. [Verified Benchmark Progression](#6-verified-benchmark-progression)

### Part II — Historical Decision Log (`TE-1` to `TE-10`)
7. [Historical Decision Log (Proposed Options, Decisions & Rejected Alternatives)](#7-historical-decision-log-te-1-to-te-10)

---

## Part I — Living Test Environment Documentation & Operational Rules

## 1. Test Environment & Configuration Architecture

The test suite runs against a **real, on-disk MariaDB database** — **not** SQLite `:memory:` — to preserve 100% production parity for financial calculations, `lockForUpdate()`, `DECIMAL` precision, MySQL `ENUM`s, foreign keys, and `utf8mb4` collations.

| Aspect | Active Configuration | Source |
| :--- | :--- | :--- |
| **Database Engine** | `10.4.32-MariaDB` (`127.0.0.1:3306`, Windows service `mysql`) | `SHOW VARIABLES` / `sc.exe qc mysql` |
| **Test Database** | `DB_CONNECTION=mysql`, `DB_DATABASE=market_pos_test` | [`phpunit.xml`](../../phpunit.xml), [`.env.testing`](../../.env.testing) |
| **Parallel Runner** | `brianium/paratest` `^7.8` (locked at `v7.8.5` for PHP `8.3.38`) | [`composer.json`](../../composer.json), [`composer.lock`](../../composer.lock) |
| **Test Framework** | PHPUnit `11.5.55` (no Pest — all tests must be PHPUnit classes) | [`composer.json`](../../composer.json) |
| **Non-DB Drivers** | `CACHE_STORE=array`, `SESSION_DRIVER=array`, `MAIL_MAILER=array`, `BROADCAST_CONNECTION=null`, `QUEUE_CONNECTION=sync`, `BCRYPT_ROUNDS=4` | [`phpunit.xml`](../../phpunit.xml) |
| **Noise / Dev Tools Off** | `DEBUGBAR_ENABLED=false`, `LOG_CHANNEL=null`, `TELESCOPE_ENABLED=false`, `PULSE_ENABLED=false`, `NIGHTWATCH_ENABLED=false` | [`phpunit.xml`](../../phpunit.xml) |
| **DB Reset Strategy** | `RefreshDatabase` (`67` of `81` test files, including `6` inheriting via `PosTerminalTestCase`; `0` use `DatabaseMigrations` or `DatabaseTransactions`) | `tests/` |
| **Suite Footprint** | `81` test files, `732` tests, `6,959` assertions, `1` skipped (`0` failures), `101` migration files (no schema dump) | Parallel suite output |

> **Log Assertions Note:** Setting `LOG_CHANNEL=null` in [`phpunit.xml`](../../phpunit.xml) prevents disk writes to `storage/logs/laravel.log` during exception tests without breaking any assertions, because all log tests mock `Log::shouldReceive(...)` (e.g., `BusinessLogicExceptionHandlerTest.php`).

---

## 2. Running Tests (Standard Commands & Practical Tips)

### Full Test Suite (Parallel — ~2 Minutes)
```powershell
php artisan test --parallel --processes=8 --compact
```
- **Optional higher CPU saturation (unbenchmarked):** This workstation has 20 logical cores; `--processes=12` or `--processes=14` may shave further seconds off Livewire rendering now that MariaDB I/O is tuned.
- **Optional method-level balancing (`--functional`):** ParaTest `v7.8.5` natively supports `--functional` with Laravel's `ParallelRunner`, queuing individual test methods and `#[DataProvider]` cases (e.g., `SavesAndFinalizesDocumentTest`'s 51 dataset runs) instead of files.
- **When to pass `--recreate-databases`:** Only needed when you want Laravel to `DROP DATABASE` / `CREATE DATABASE` on each worker's database container (e.g., after changing extra DB-level objects or re-triggering `ParallelTesting::setUpTestDatabase` hooks). With `RefreshDatabase`, `migrate:fresh` already runs once per worker on every new command automatically.

### Targeted Single-File & Filtered Runs
```powershell
# Single file (do NOT pass --parallel for a single file)
php artisan test --compact tests/Feature/PosTerminalCheckoutTest.php

# Single method filter
php artisan test --compact --filter=test_checkout_deducts_stock_correctly
```
- **Windows PowerShell caveat:** Never pass `|` inside `--filter="a|b"` on Windows (`cmd.exe` splits on `|`). Run separate `--filter=` invocations instead.

### Re-Enabling Xdebug On Demand (Debugging / Coverage)
Xdebug remains loaded in Herd's `php.ini`, just set to `xdebug.mode=off`. Re-enable it for a single command without editing `php.ini`:
```powershell
# Step debugging
$env:XDEBUG_MODE="debug"; php artisan test --compact --filter=SomeTest; Remove-Item Env:XDEBUG_MODE

# Code coverage
$env:XDEBUG_MODE="coverage"; php artisan test --coverage --compact; Remove-Item Env:XDEBUG_MODE
```
> **Herd GUI Note:** Toggling Xdebug inside Laravel Herd's GUI may overwrite `xdebug.mode` in `C:\Users\ASUS\.config\herd\bin\php83\php.ini`.

---

## 3. Laravel 12 Parallel Isolation & Database Reset Traits

### Built-In Worker Isolation (Zero Custom Hooks Required)
When `php artisan test --parallel --processes=8` runs, ParaTest spawns **8 separate OS PHP processes** (`TEST_TOKEN=1..8`), and Laravel 12 isolates every shared resource automatically:

| Resource | Isolation Mechanism | Verified Vendor Source |
| :--- | :--- | :--- |
| **PHP Memory / Container / Statics** | Separate OS `php.exe` per worker (Spatie permission cache, `RefreshDatabaseState::$migrated`, etc. never collide) | ParaTest `WrapperRunner` |
| **MariaDB Database** | Dedicated schema per worker: `market_pos_test_test_1` … `market_pos_test_test_8` (`lockForUpdate()`, sequences, rollbacks fully isolated) | `Illuminate\Testing\Concerns\TestDatabases` (`L198-209`) |
| **Fake Storage Disks** | `Storage::fake($disk)` natively appends `_test_{token}` (`storage/framework/testing/disks/{disk}_test_{token}`) | `Illuminate\Support\Facades\Storage` (`L99-103`) |
| **Compiled Blade Views** | Dedicated folder `storage/framework/views/test_{token}` (deleted on teardown) | `Illuminate\Testing\Concerns\TestViews` (`L47-56`) |
| **Cache Prefix** | Prefixed per worker with `test_{token}_` | `Illuminate\Testing\Concerns\TestCaches` (`L36-42`) |

### Database Reset Traits Compared (`DatabaseMigrations` vs. `RefreshDatabase` vs. `DatabaseTransactions`)

| Trait | Runs Migrations | Cleanup Between Tests | Repeat `php artisan test` Runs | Auto-Heals Broken Transactions? |
| :--- | :--- | :--- | :--- | :--- |
| **`DatabaseMigrations`** | **`migrate:fresh` before EVERY test method** (+ `migrate:rollback` after) | Drops & recreates every table per test | Runs `migrate:fresh` **732 times** (extremely slow) | Yes |
| **`RefreshDatabase`** *(project standard)* | **`migrate:fresh` ONCE per PHP process/worker** (NOT per file, NOT per method) | `BEGIN` → test → `ROLLBACK` | Runs `migrate:fresh` **1× per worker** on every new command (`RefreshDatabaseState::$migrated` resets in memory) | **Yes** (`! $pdo->inTransaction()` resets `$migrated = false`) |
| **`DatabaseTransactions`** | **Serial:** never (expects pre-migrated DB). **Parallel:** incremental `migrate` once per worker | `BEGIN` → test → `ROLLBACK` | Without `--recreate-databases`: `"Nothing to migrate"` (~0s startup); must pass `--recreate-databases` if editing an existing migration | **No** (committed/DDL rows leak until `--recreate-databases`) |

**What `--recreate-databases` actually does:** It runs `DROP DATABASE IF EXISTS market_pos_test_test_{token}` at worker startup (`TestDatabases.php#L31-L73`). With `RefreshDatabase`, omitting `--recreate-databases` does **not** skip `migrate:fresh` on repeat runs — it only skips dropping/recreating the empty database container.

---

## 4. Modular `PosTerminal` Test Suite Structure

Previously, `tests/Feature/PosTerminalTest.php` (`4,627` lines / `130` methods) created a severe tail-worker bottleneck under ParaTest (one worker ran ~18% of the entire suite sequentially while 7 workers sat idle). It was split into a shared abstract base class plus **6 cohesive domain files** matching the flat `tests/Feature/PosTerminal*Test.php` convention:

| File | Methods | Scope |
| :--- | :---: | :--- |
| [`PosTerminalTestCase.php`](../../tests/Feature/PosTerminalTestCase.php) | Base class | Shared `RefreshDatabase`, `$company` / `$store` / `$user` / `$variant`, `setUp()`, and `protected grantPosPermissions(User $user)` |
| [`PosTerminalCatalogAndStoreTest.php`](../../tests/Feature/PosTerminalCatalogAndStoreTest.php) | `25` | Render/auth/shortcuts/payment UI, store switching & isolation, catalog search, pagination, view data |
| [`PosTerminalQuickCreateTest.php`](../../tests/Feature/PosTerminalQuickCreateTest.php) | `13` | Inline shipping destination & customer creation, validation, store assignment, RPC exception handling, extra-item presets |
| [`PosTerminalCheckoutTest.php`](../../tests/Feature/PosTerminalCheckoutTest.php) | `22` | Core checkout happy paths, stock deduction, multi-variant, shipping/extra items, payment methods, deactivated items, duplicate variant IDs, direct `PosCheckoutService` DTO tests |
| [`PosTerminalPricingAndDiscountsTest.php`](../../tests/Feature/PosTerminalPricingAndDiscountsTest.php) | `14` | Item/global/dual discounts, min-price & non-negotiable enforcement, wholesale pricing & thresholds |
| [`PosTerminalValidationTest.php`](../../tests/Feature/PosTerminalValidationTest.php) | `21` | Payload validation rules (cart, variant, qty, price type, discount pairs, extra items, payment methods, graceful non-`Halt` errors) |
| [`PosTerminalHeldCartsTest.php`](../../tests/Feature/PosTerminalHeldCartsTest.php) | `35` | Hold cart creation/notes/events/relations, draft search/rehydration, in-place finalize/rehold/discard, cross-store/deleted/settled guards, atomic `holdAndResumeDraft()` |
| **Total (split from `PosTerminalTest.php`)** | **`130`** | **Exact parity verified (`732` tests / `6,959` assertions / `1` skipped / `0` failures)** |

These live alongside the 12 existing focused sibling files (`PosTerminalBarcodeScanTest`, `PosTerminalCashShiftTest`, `PosTerminalCoverageGapsTest`, `PosTerminalExceptionHandlingTest`, `PosTerminalExceptionRegressionTest`, `PosTerminalFractionalQuantityTest`, `PosTerminalLocaleTest`, `PosTerminalPermissionsTest`, `PosTerminalReturnTest`, `PosTerminalRunPosActionTest`, `PosTerminalRunPosRpcTest`, `PosTerminalSoundTest`).

---

## 5. Local Workstation Tuning Reference (Non-Git / Dev Machine Only)

These machine-local optimizations are **not** committed to Git and must be re-applied if setting up a new Windows developer machine.

### A. Herd PHP 8.3 CLI (`C:\Users\ASUS\.config\herd\bin\php83\php.ini`)
```ini
opcache.enable_cli=1
xdebug.mode=off
```
- `zend_extension="...xdebug-8.3.dll"` remains enabled so Xdebug can be turned on per command via `XDEBUG_MODE`.
- Note: `ini_get('xdebug.mode')` returns `""` (PHP parses unquoted `off` as empty string), and `xdebug_info('mode')` returns `[]`.

### B. Local XAMPP MariaDB (`C:\xampp\mysql\bin\my.ini` — Active Service `--defaults-file`)
All values verified live via `SHOW VARIABLES`:

```ini
innodb_buffer_pool_size=512M
innodb_log_file_size=64M
innodb_log_buffer_size=32M
innodb_flush_log_at_trx_commit=2
innodb_doublewrite=0
innodb_io_capacity=2000
innodb_io_capacity_max=4000
innodb_lock_wait_timeout=50

tmp_table_size=64M
max_heap_table_size=64M
query_cache_type=0
query_cache_size=0
table_definition_cache=2000
skip_name_resolve=1
```

> [!CAUTION]
> **Production Safety Rule:** Never copy `innodb_flush_log_at_trx_commit=2` or `innodb_doublewrite=0` to a **production** POS database server.
> - On a power loss or OS crash, `flush=2` can lose up to 1 second of committed transactions, and `doublewrite=0` removes torn-page crash protection.
> - On a local developer laptop, neither setting changes SQL syntax, locking, `DECIMAL` math, `ENUM`s, or transaction/rollback behavior — they only eliminate NTFS disk-flush stalls.

- **`skip_name_resolve=1` caveat:** Verified `root@127.0.0.1` and `root@::1` exist in `mysql.user`. If phpMyAdmin's optional `pma@localhost` control user ever displays a warning, comment out `skip_name_resolve=1` and restart `mysql`.
- **Restarting `mysql` on Windows:** Requires Administrator privileges (`services.msc` → `mysql` → **Restart**, or `Start-Process powershell -Verb RunAs -ArgumentList "Restart-Service mysql"`).

### C. Windows Defender Exclusions (Manual OS Setting)
Configured locally to eliminate NTFS real-time scanning overhead on PHP opens and InnoDB writes:
- Paths: `C:\xampp\mysql\data`, `C:\xampp\tmp`, `D:\Herd\markt_pos`, `C:\Users\ASUS\.config\herd`
- Process: `C:\xampp\mysql\bin\mysqld.exe`

---

## 6. Verified Benchmark Progression

| Stage | Configuration / Change | Scope | Result | Duration | Notes |
| :--- | :--- | :--- | :--- | :---: | :--- |
| **Baseline (Old)** | Serial PHP + Xdebug `debug,coverage` + default MariaDB | Old full suite | `551` tests (`4,312` assertions) | **`06:53`** (`413.08s`) | Before 181 new POS & `AR-14` tests were added |
| **Baseline (Old)** | Serial PHP + Xdebug `debug,coverage` + default MariaDB | 9 `AR-14` files | `154` tests (`2,027` assertions) | **`05:44`** (`344.33s`) | Full 732-test suite serially would be ~11–15+ min |
| **Baseline (Single)** | Serial PHP + Xdebug `debug,coverage` + default MariaDB | `PrintInvoiceAuthorizationTest` | `5` tests (`6` assertions) | **`59.08s`** | Pure unit `LocaleServiceTest`: `0.55s` |
| **After Option A** | `xdebug.mode=off` + `opcache.enable_cli=1` | `PrintInvoiceAuthorizationTest` | `5` tests (`6` assertions) | **`43.75s`** (~26% faster) | Pure unit `LocaleServiceTest`: **`0.40s`** (~27% faster) |
| **After Option B1** | + `brianium/paratest` `v7.8.5` (`--parallel --processes=8`) | **Full suite** | `732` tests (`6,959` assertions, `1` skipped) | **`05:34.531`** (`18 MB`) | 0 failures; 33% more tests than old `06:53` run |
| **After Option B3.2** | + Split `PosTerminalTest.php` → `PosTerminalTestCase` + 6 files | **Full suite** | `732` tests (`6,959` assertions, `1` skipped) | **`04:39.168`** (`18 MB`) | **−55.4s (~17% faster)**; eliminated tail worker |
| **After C1 (R1) + E3 + E4** | + `my.ini` (`flush=2`, `buffer=256M`) + `phpunit.xml` flags + Defender exclusions | **Full suite (warm)** | `732` tests (`6,959` assertions, `1` skipped) | **`01:57.203`** (`16 MB`) | **~2.4× faster than B3.2 / ~2.8× faster than B1** |
| **After C1 (R2)** | + `my.ini` (`buffer=512M`, `log_buffer=32M`, `doublewrite=0`, `io_capacity=2000`, `query_cache=0`, `table_def=2000`, `skip_name_resolve=1`) | **Full suite (cold)** | `732` tests (`6,959` assertions, `1` skipped) | **`02:17.012`** (`16 MB`) | Normal cold-restart variance; MariaDB I/O no longer the primary bottleneck |

---

## Part II — Historical Decision Log (`TE-1` to `TE-10`)

## 7. Historical Decision Log (Proposed Options, Decisions & Rejected Alternatives)

| ID | Topic | Chosen Decision | Proposed / Rejected Alternatives & Why |
| :--- | :--- | :--- | :--- |
| **TE-1** | **Test Database Engine (Option D)** | Stay on **real MariaDB `10.4.32`** (`market_pos_test`). | **SQLite `:memory:` (Option D — removed from plan):** Immediately breaks on MySQL-only migrations (`ALTER TABLE sequences MODIFY COLUMN type ENUM(...)` and multi-table `UPDATE ... INNER JOIN`), ignores `lockForUpdate()`, uses dynamic numeric typing instead of strict `DECIMAL`, differs in FK/collation semantics, and risks false confidence on financial/concurrency POS bugs. |
| **TE-2** | **PHP Runtime Tuning (Option A)** | Set `xdebug.mode=off` (keeping `zend_extension` for on-demand `XDEBUG_MODE`) and `opcache.enable_cli=1` globally in Herd's PHP 8.3 `php.ini`. | **Per-script `XDEBUG_MODE=off` only:** Leaves `opcache.enable_cli=0` and forgets to disable Xdebug when running plain `php artisan test` directly in the terminal. |
| **TE-3** | **Parallel Execution (Option B1)** | Install `brianium/paratest` `^7.8` (`v7.8.5`, `require-dev`) and run `php artisan test --parallel --processes=8 --compact` with Laravel 12's native per-worker DB/storage/view/cache isolation. | **Staying single-threaded:** Left 19 of 20 CPU cores idle. **Custom `Storage::fake()` parallel hook:** Verified unnecessary because Laravel 12's `Storage::fake()` already appends `_test_{token}` natively. |
| **TE-4** | **DB Reset Strategy (`B2` / `RefreshDatabase`)** | Keep **`RefreshDatabase`** on all 62 DB-touching test files. | **Switching 62 files to `DatabaseTransactions`:** Would skip migrations on repeat parallel runs, but removes `RefreshDatabase`'s automatic recovery when a test triggers a commit/DDL, requires manual pre-migration for serial runs, and risks dirty state leaking between runs until `--recreate-databases`. |
| **TE-5** | **Large Single Test File (`B3.2`)** | Split `PosTerminalTest.php` (`4,627` lines, `130` methods) into `PosTerminalTestCase.php` + **6 domain test files** (`25`/`13`/`22`/`14`/`21`/`35` methods). | **Relying only on `--functional` (`B3.1`):** Works with zero code changes, but still leaves a 4,627-line file that is harder to read/maintain and adds slight per-test IPC dispatch overhead. Splitting permanently fixed both tail-worker imbalance (`05:34.531` → `04:39.168`) and daily maintainability; `--functional` remains available optionally anytime. |
| **TE-6** | **Local MariaDB `my.ini` Tuning (`C1` R1 & R2)** | Apply `innodb_buffer_pool_size=512M`, `innodb_log_buffer_size=32M`, `innodb_flush_log_at_trx_commit=2`, `innodb_doublewrite=0`, `innodb_io_capacity=2000`/`4000`, `query_cache_type=0`/`query_cache_size=0`, `table_definition_cache=2000`, `skip_name_resolve=1` locally (keeping `innodb_log_file_size=64M`). | **Leaving XAMPP defaults (`flush=1`, `buffer=16M`, `query_cache=ON`, `table_def=400`, `io_capacity=200`):** Caused severe Windows NTFS fsync stalls and global query-cache mutex contention across 8 parallel workers (`04:39.168` → **`01:57.203`** warm / **`02:17.012`** cold). Note: Round 2 proved MariaDB disk I/O is no longer the dominant bottleneck. |
| **TE-7** | **`phpunit.xml` Flags & OS Exclusions (`E3`, `E4`)** | Add `DEBUGBAR_ENABLED=false` and `LOG_CHANNEL=null` to `phpunit.xml`; exclude MariaDB data/temp, `mysqld.exe`, repo, and Herd folders in Windows Defender. | **Keeping `LOG_CHANNEL=stack`/`single` in tests:** Wrote thousands of debug/warning lines to `storage/logs/laravel.log` unnecessarily when zero tests read that file directly. |
| **TE-8** | **Migration Schema Squashing (`C2` — Deferred)** | **Deferred** (optional future optimization). Run `php artisan schema:dump` without `--prune` only if cold-start migration time becomes painful again. | **Applying immediately:** Adding a SQL dump while pre-MVP migrations might still be edited creates slight stale-dump risk, and ~2 minutes for the full 732-test suite already meets the user's speed goal. |
| **TE-9** | **Once-Per-DB `RolesAndPermissionsSeeder` (`E1` — Deferred)** | **Deferred** (optional future optimization). | **Refactoring ~30+ test `setUp()` methods now:** Moderate refactor for an estimated 10%–25% gain; not worth the churn once the full suite runs in ~2 minutes. |
| **TE-10** | **Docker `tmpfs` & WSL2 Migration (`C3` — Rejected/Deferred)** | **Rejected / Deferred** for local Windows development; stick with native Windows Herd + tuned XAMPP `mysql` service (`AUTO_START`). | **Docker `tmpfs` MariaDB:** Adds 1–2 GB RAM + Docker Desktop startup + Windows↔WSL2 TCP bridge latency for diminishing returns after `C1`. **MariaDB-only in WSL2:** Misses the biggest WSL2 win (fast Linux `ext4` PHP I/O) while adding idle-sleep complexity. **Full WSL2 move (PHP + Composer + MariaDB + repo in `~/...`):** Fastest possible setup on Windows, but a full ~30–60 min dev-environment migration off Herd/XAMPP — unnecessary at ~2 min suite runtime. |
