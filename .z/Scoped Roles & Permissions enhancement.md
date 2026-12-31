### 1. Why Your Instinct Is Spot-On

Right now, [RoleForm.php](file:///d:/Herd/markt_pos/app/Filament/Resources/Roles/Schemas/RoleForm.php#L79-L115) shows **every permission** from [config/company_permissions.php](file:///d:/Herd/markt_pos/config/company_permissions.php) in one flat screen.

That creates two real traps for a Company Admin creating custom roles:

1. They create a custom role for branch staff (e.g., *"Branch Supervisor"*), check **Roles**, **Company Settings**, or **Delete Brand**, assign it to a store user — and when it doesn't work (because our code blocks store-level users), they report it as a bug.
2. Or the opposite: they check **Store Settings** (`manage_store_settings`) on a Company-Level role, even though [StoreSettingsPage.php](file:///d:/Herd/markt_pos/app/Filament/Pages/StoreSettingsPage.php#L47) only works for store-level users.

---

### 2. The Key Insight: Scope Goes on **Both** Permissions *and* Roles

Tagging each **Permission** as `company`, `store`, or `both` is half the puzzle. The other half is giving each **Role** a level (`company` or `store`) so the UI knows what to show:

1. **Every Permission has a scope (`company`, `store`, or `both`):**
   - **`company` only:** `Roles`, `Stores`, Company `Settings` (`view_any_setting`, `update_setting`), `delete_brand`, `delete_vendor`, `delete_customer`, etc.
   - **`store` only:** `manage_store_settings`.
   - **`both` (shared):** `Products`, `Sale Invoices`, `Purchase Invoices`, `POS`, `Cash Shifts`, `Users`, viewing/creating `Brands`/`Vendors`/`Customers`, etc.
2. **Every Role has a level (`company` or `store`):**
   - Standard roles: `Company Admin` & `Accountant` → `company`; `Store Manager`, `Cashier`, `Stock Clerk` → `store`.
   - Custom roles: when creating a new role, the admin first picks **"Role Level: Company-Level or Store-Level"**.
3. **Everything becomes idiot-proof automatically:**
   - **On the Role screen ([RoleForm.php](file:///d:/Herd/markt_pos/app/Filament/Resources/Roles/Schemas/RoleForm.php)):**
     - Picking **Store-Level Role** automatically shows **only** `store` + `both` permissions (hides `Stores`, `Roles`, `Company Settings`, `delete_brand`/`vendor`/`customer`).
     - Picking **Company-Level Role** automatically shows **only** `company` + `both` permissions (hides `manage_store_settings`).
   - **On the User screen ([UserForm.php](file:///d:/Herd/markt_pos/app/Filament/Resources/Users/Schemas/UserForm.php)):**
     - Store-level users can only be assigned **Store-Level roles**.
     - Company-level users can only be assigned **Company-Level roles** (and `store_id` hides automatically for *any* company-level role, not just hardcoded `company_admin`).
   - **Backend validation** rejects mismatched role/permission or user/role combinations so nothing can slip through.

---

### 3. Single Config + DB Column vs. 3 Separate Config Files


| Option                                                                                                                                      | Verdict         | Why                                                                                                                                                                                                                                                                                                                              |
| ------------------------------------------------------------------------------------------------------------------------------------------- | --------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Single `config/company_permissions.php` with `scope` per permission + `scope` column on `roles` (and optional `scope` on `permissions`)** | **Recommended** | One clean source of truth! Especially important because some modules are**mixed** — e.g., `Settings` has `update_setting` (`company`) and `manage_store_settings` (`store`), and `Brands` has `create_brand` (`both`) and `delete_brand` (`company`). Keeping them in one file avoids splitting the same module across 3 files. |
| **3 Separate Config Files (`company`, `store`, `shared`)**                                                                                  | Not recommended | Splits mixed modules (`Brands`, `Vendors`, `Customers`, `Settings`) across multiple files, makes maintenance harder, and **still** requires a `scope` column on `roles` anyway.                                                                                                                                                  |

---

### 4. Effort & Timing

- **Effort:** ~1 day (1 small migration adding `scope` on `roles`, 1 `PermissionScope` Enum, updating `company_permissions.php`, `RoleForm`, `UserForm`, backend guards, and PHPUnit tests).
- **Timing:** Great **separate enhancement** to add to the TODO list in [srs.md](file:///d:/Herd/markt_pos/.z/srs.md) (after MVP / Phase 1 & Phase 2), since our code-level guards already protect security today — this makes role management clean and mistake-proof for admins.
