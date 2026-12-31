# Implementation Plan — Safely Disabling User Transfer Between Stores (MVP v1)

## Context & Problem Statement
When a Company-Level user (e.g., `company_admin`) opens a Store record (e.g., Maadi Store) in Filament (`Stores` resource → `UsersRelationManager`) and clicks **"Add User to Store"** (`AssociateAction`), the dropdown lists users who are already assigned to other branches (e.g., a cashier in Nasr City). Selecting that user silently moves them from Nasr City to Maadi with only a generic save toast, no warning, no open-cash-shift protection, and immediate forced logout via `HandleUserTransfer`.

Because properly supporting staff transfers between stores requires a full workflow (explicit transfer UX, open cash shift verification, role compatibility checks, audit log / transfer history, cross-store reporting considerations), **user transfers between stores are deferred to v2.0+ (Out of Scope for v1)** and must be safely disabled across all UI and backend layers in MVP v1.

---

## 1. Complete Audit — Every Place `users.store_id` Can Currently Change

1. **`app/Filament/Resources/Stores/RelationManagers/UsersRelationManager.php` (`L71-L97`)**
   - `AssociateAction::make()` uses `recordSelectOptionsQuery` that returns users from **all stores** in the company (excluding only `$actor->id` and `company_admin`), allowing silent cross-store transfer (e.g., Nasr City → Maadi).
   - Also checks `auth()->user()->can('update_store')` instead of `update_user` and does not verify `User::isManageableBy($actor)` or whether the target store is active.
   - Displays only `recordTitleAttribute('name')` without showing current store assignment or any warning that selecting a user removes them from their current store or converts a Company-Level user into a Store-Level user.
2. **`app/Filament/Resources/Users/Schemas/UserForm.php` (`L75-L157`)**
   - `Select::make('store_id')` remains editable on `EditUser` for Company-Level users, allowing them to change an existing store user from Store A to Store B or clear `store_id` to `null`.
   - `Select::make('role')` still offers `Roles::COMPANY_ADMIN->value` even when editing an existing store-level user (`store_id !== null`).
3. **`app/Filament/Resources/Users/Pages/EditUser.php` (`L46-L103`)**
   - Allows saving a changed `store_id` on an existing user.
   - In `mutateFormDataBeforeSave()` (`L51-L56`), changing a store-level user's role to `company_admin` automatically wipes `$data['store_id'] = null` without open-shift checks or warning.
4. **`app/Observers/UserObserver.php`, `app/Events/UserTransferred.php`, `app/Listeners/HandleUserTransfer.php`**
   - Currently listen to `User::updated` *after* `store_id` changes (`$oldStoreId !== null && $oldStoreId !== $newStoreId`) and react by revoking DB sessions and sending a database notification, instead of preventing the transfer.
   - Does not fire or revoke sessions on `null -> Store A` (assigning a Company-Level user to a specific store), even though a Company-Level user may have active POS sessions or an open `CashShift` in another branch.
5. **`tests/Feature/UserTransferTest.php`**
   - Currently tests the active transfer event/listener behavior (`Store A -> Store B` dispatching `UserTransferred`, revoking sessions, sending notification; `null -> Store A` not dispatching).

---

## 2. All Four `users.store_id` Transitions Analyzed

| Transition | Meaning | MVP v1 Policy |
| :--- | :--- | :--- |
| **`Store A -> Store B`** | Moving an existing branch user to another branch | **Strictly Blocked** (model + UI + form) |
| **`Store A -> null`** | Removing store assignment / promoting store user to Company-Level (`company_admin` or all-stores) | **Strictly Blocked** (model + UI + form; deactivate old account and create a new Company-Level account instead) |
| **`null -> Store A`** | First-time assignment of an unassigned (`store_id = null`) non-admin Company-Level user to a specific branch | **Allowed with Strict Guards** (non-`company_admin` only, no open `CashShift`, target store must be active, clear confirmation warning, immediate session revocation) |
| **New User Creation** | Choosing `store_id` (or `null` for Company-Level) inside `CreateUser` | **Unchanged / Allowed** |

---

## 3. Implementation Plan — Safely Disabling User Transfer for MVP v1

### Step 1 — Model-Level Hard Guard (`app/Observers/UserObserver.php`)
Enforce immutability inside `UserObserver::updating(User $user)` so **no code path anywhere** (Filament forms, `AssociateAction`, tampered Livewire payloads, or direct Eloquent `update()`) can bypass the rule:
- **Block `Store A -> Store B` AND `Store A -> null`:**
  - When `$user->isDirty('store_id')`, `$user->getOriginal('store_id') !== null`, and `$user->store_id !== $user->getOriginal('store_id')`:
    - Throw a localized domain exception (e.g., `DeletionException::userStoreTransferNotAllowed()` or `BusinessLogicException`):
      - EN: *"Transferring a user between stores or removing their store assignment is not supported in this version. Please deactivate this account and create a new account in the target store."*
      - AR: localized equivalent in `lang/ar/deletion.php` (or dedicated user/deletion translation keys).
- **Guard First-Time Assignment (`null -> Store A`):**
  - Because every user with `store_id === null` is currently a **Company-Level** user (who can switch branches and open a `CashShift` in POS!), whenever `$user->isDirty('store_id')`, `$user->getOriginal('store_id') === null`, and `$user->store_id !== null`:
    1. Reject if the user holds the `company_admin` role (a `company_admin` must remain `store_id = null`).
    2. Reject if the target store is inactive (`! Store::query()->whereKey($user->store_id)->where('is_active', true)->exists()`).
    3. Reject if the user has any **open `CashShift`** (`CashShift::query()->withoutGlobalScope('store')->where('user_id', $user->id)->open()->exists()`) — must close open cash shifts first.
    4. In `UserObserver::updated(User $user)`, when `$oldStoreId === null && $newStoreId !== null`, immediately revoke all active DB sessions for `$user->id` (via `SafeDeletionService::make()->revokeSessionsForUser((int) $user->id)`) so the user's next login is cleanly scoped to their newly assigned branch.

### Step 2 — Harden `UsersRelationManager.php` (`AssociateAction`)
File: `app/Filament/Resources/Stores/RelationManagers/UsersRelationManager.php` (`L71-L97`)
- **Only show unassigned users:** Add `->whereNull('users.store_id')` inside `recordSelectOptionsQuery()` (alongside excluding `$actor->id`, restricting to `$actor->company_id`, and excluding `Roles::COMPANY_ADMIN->value`). Users already belonging to another store (e.g., Nasr City cashiers) will **never** appear in Maadi Store's dropdown.
- **Fix authorization & visibility:**
  - Restrict `->visible(...)` and `->authorize(...)` to **Company-Level users** (`$actor?->isCompanyLevel()`) who have **`update_user`** permission (fixing the current `update_store` mismatch) **and** only when the owner `Store` is active (`(bool) $this->getOwnerRecord()->is_active`).
- **Clear confirmation warning in modal:**
  - Add modal description / warning helper text explaining clearly that assigning an unassigned (Company-Level) user to this store permanently pins them to this branch (cannot be changed later in v1) and immediately logs them out of all active sessions.
- **Graceful exception handling:**
  - Catch `DeletionException` / `BusinessLogicException` inside the associate action execution, display a Filament danger `Notification` (`$e->getTitle()` / `$e->getMessage()`), and throw `(new Halt)->rollBackDatabaseTransaction(true)` per project Filament exception handling rules.

### Step 3 — Lock `store_id` & `company_admin` Role on Existing Store Users (`UserForm.php` & `EditUser.php`)
Files:
- `app/Filament/Resources/Users/Schemas/UserForm.php` (`L75-L157`)
- `app/Filament/Resources/Users/Pages/EditUser.php` (`L46-L103`)

Changes:
1. **`UserForm.php` — `Select::make('store_id')`:**
   - When editing a user who already has a store (`$record !== null && $record->store_id !== null`):
     - Chain **`->disabled()->dehydrated(true)`** (preserving the existing value on submit).
     - Add a clear **`->helperText(...)`** explaining: *"Store assignment cannot be changed once set. To move this user to another branch, deactivate this account and create a new account in the target store."*
   - When creating a new user or editing an unassigned (`store_id === null`) non-admin user:
     - Keep selectable with clear helper text explaining that once a store is assigned, it cannot be changed later in this version.
2. **`UserForm.php` — `Select::make('role')`:**
   - When editing an existing store-level user (`$record?->isStoreLevel()`), exclude `Roles::COMPANY_ADMIN->value` from the selectable role options so the UI never offers a promotion that would require clearing `store_id`.
3. **`EditUser.php`:**
   - In `mutateFormDataBeforeSave()`: only set `$data['store_id'] = null` when `role === company_admin` if `$this->getRecord()->store_id === null` (never wipe an existing store-level user's `store_id`).
   - In `beforeSave()`: validate store assignment changes cleanly (blocking `Store A -> Store B`, `Store A -> null`, and invalid `null -> Store A` with open shifts / inactive store / `company_admin` role), sending a danger `Notification` and calling `$this->halt(true)` on failure.

### Step 4 — Document v2.0 User Transfer Roadmap in `.z/Out of Scope for v1.md`
File: `.z/Out of Scope for v1.md` (currently line 127: `- [ ] implement Audit Logs / Transfer History for moving users between stores`)
- Expand line 127 into a full **User Transfer Between Stores (v2.0+)** specification covering:
  - Dedicated explicit **"Transfer User"** workflow (never silent `AssociateAction`), showing current branch, target branch, and impact summary.
  - Mandatory open `CashShift` guard (block transfer while any open shift exists).
  - Active target-store validation.
  - Role/level compatibility validation (Store-to-Store vs. Company-Level promotion/demotion).
  - Immediate session revocation & database notification to the transferred user.
  - Immutable `user_transfer_logs` audit table (`user_id`, `company_id`, `from_store_id`, `to_store_id`, `transferred_by`, `reason`, `transferred_at`).
  - Cross-store historical audit/reporting handling.

### Step 5 — Clean Up Dormant Transfer Code & Update Tests
- **Dead code cleanup (pending user confirmation below):**
  - Remove `app/Events/UserTransferred.php` and `app/Listeners/HandleUserTransfer.php` (no longer dispatched once store transfers are disabled for v1).
- **Comprehensive PHPUnit test suite (`tests/Feature/UserTransferTest.php` + `tests/Feature/Deletion/FilamentSafeDeleteActionsTest.php`):**
  - Verify `Store A -> Store B` throws domain exception on direct Eloquent `$user->update(['store_id' => $storeB->id])` and DB retains `Store A`.
  - Verify `Store A -> null` throws domain exception on direct Eloquent `$user->update(['store_id' => null])` and DB retains `Store A`.
  - Verify `EditUser`:
    - `store_id` is disabled for an existing store-level user and `company_admin` is excluded from their role options.
    - Tampering with `store_id` or `role = company_admin` on an existing store-level user is rejected cleanly without mutating DB.
    - Normal edits on an existing store-level user (name, phone, email, switching between `cashier` and `store_manager`, active toggle) still work cleanly.
  - Verify `UsersRelationManager` (`AssociateAction`):
    - Dropdown excludes users already assigned to another store (e.g., Nasr City cashier does NOT appear on Maadi store), excludes `company_admin`, and includes unassigned (`store_id = null`) non-admin users.
    - Hidden/unauthorized for store-level actors, users without `update_user`, and inactive owner stores.
    - First-time assignment (`null -> Store A`) succeeds for an eligible unassigned user and revokes their active DB sessions.
    - First-time assignment (`null -> Store A`) is blocked if the user has an open `CashShift`, is a `company_admin`, or target store is inactive.

---

## 4. Side-Effects Audit (Verified Across Codebase)
1. **Existing Tests (836+ tests):** Across the entire `tests/` directory, **only** `tests/Feature/UserTransferTest.php` ever calls `$user->update(['store_id' => ...])` on an existing user — zero unrelated tests are impacted.
2. **`SafeDeletionService.php`:** Keeping `->withoutGlobalScope('store')` in `checkUser()` (`L432-L456`) and `assertCanDeactivateUserLocked()` (`L705`) has **zero negative side effects** and continues protecting cases where a Company-Level user created invoices/shifts in Store B before being assigned to Store A (`null -> Store A`).
3. **Database Schema:** Zero migrations required.

---

## 5. Open Decisions to Confirm Before Implementing
1. **First-time assignment (`null -> Store A`):** Confirm keeping first-time assignment for unassigned (`store_id = null`) non-admin users (with open-shift guard, active-store guard, warning modal, and session revocation), while strictly blocking all changes once `store_id !== null` (`Store A -> Store B` and `Store A -> null`).
2. **Dead code cleanup:** Confirm removing `app/Events/UserTransferred.php` and `app/Listeners/HandleUserTransfer.php` (since full transfer support is tracked for v2.0+ in `.z/Out of Scope for v1.md`) and repurposing `tests/Feature/UserTransferTest.php` to verify the disabled-transfer and guarded-first-assignment rules.
