<?php

namespace App\Support;

use App\Exceptions\DeletionException;
use App\Models\Store;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Context;

/**
 * Stateless, Laravel Octane-safe request-scoped cache and guard for frozen (inactive) stores.
 *
 * Centralizes the "Closed / Inactive Store Is Frozen" invariant enforced across every
 * `BelongsToStore` model and store-owned child model (`AttributeValue`,
 * `ProtectsFinalizedDocumentItem`).
 *
 * Why Laravel's hidden `Context` store instead of `static` arrays or `once()`?
 * - Mutable `static` properties leak memory and serve stale status across Octane worker ticks.
 * - `once()` cannot be surgically invalidated per store ID mid-request or mid-test when a
 *   store's `is_active` column flips via `Store::saved()` / `Store::deleted()`.
 * - Hidden `Context` keys are flushed automatically between requests/ticks and are never
 *   serialized into logs or queued job payloads.
 *
 * Use {@see self::withoutGuard()} only for legitimate system bootstrap operations — such as
 * `SeedDefaultStoreCatalogSettingsAction` seeding default `UnitOfMeasure` and `Attribute`
 * rows inside `Store::created()` when a new store is created in an inactive state.
 *
 * Save rules summary:
 * - Non-`User` store-owned records: `store_id` is strictly immutable once persisted, and writes
 *   are rejected whenever the original or target store is inactive.
 * - `User` records: creating a new user on an inactive store or changing `store_id` to/from an
 *   inactive store is blocked, while `remember_token`-only updates (forced logout) and
 *   administrative edits/deactivation on existing closed-store users remain allowed.
 */
final class ActiveStoreGuard
{
    /**
     * Hidden `Context` key storing whether the frozen-store guard is temporarily bypassed.
     */
    private const string BYPASS_KEY = 'bypass_active_store_guard';

    /**
     * Hidden `Context` key prefix for per-store cached `is_active` booleans (`store_active:{id}`).
     */
    private const string CACHE_KEY_PREFIX = 'store_active:';

    /**
     * Execute a callback with the global frozen-store write guard temporarily bypassed.
     *
     * Captures and restores the previous bypass flag inside a `finally` block so nested
     * `withoutGuard()` calls never prematurely re-enable or leak the bypass state.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function withoutGuard(Closure $callback): mixed
    {
        $previous = self::isBypassed();
        Context::addHidden(self::BYPASS_KEY, true);

        try {
            return $callback();
        } finally {
            Context::addHidden(self::BYPASS_KEY, $previous);
        }
    }

    /**
     * Determine whether the frozen-store write guard is currently bypassed in this context.
     */
    public static function isBypassed(): bool
    {
        return (bool) Context::getHidden(self::BYPASS_KEY, false);
    }

    /**
     * Determine whether the given store is active using per-request hidden `Context` memoization.
     *
     * Respects `Store`'s `BelongsToCompany` global scope, so a store belonging to another company
     * (or a non-existent store ID) resolves to `null` and fails closed as `false`, while
     * unauthenticated callers (CLI/jobs/seeders) bypass the scope automatically. Cached entries
     * are invalidated immediately by {@see self::forget()}.
     *
     * @param  int  $storeId  Primary key of the store to inspect.
     */
    public static function isStoreActive(int $storeId): bool
    {
        $cacheKey = self::CACHE_KEY_PREFIX.$storeId;

        if (Context::hasHidden($cacheKey)) {
            return (bool) Context::getHidden($cacheKey);
        }

        $isActive = (bool) Store::query()
            ->whereKey($storeId)
            ->value('is_active');

        Context::addHidden($cacheKey, $isActive);

        return $isActive;
    }

    /**
     * Invalidate the cached active state for a single store.
     *
     * Invoked from `Store::saved()` and `Store::deleted()` so mid-request or mid-test status
     * changes take effect immediately without flushing unrelated stores' cached entries.
     *
     * @param  int  $storeId  Primary key of the store whose cached entry should be removed.
     */
    public static function forget(int $storeId): void
    {
        Context::forgetHidden(self::CACHE_KEY_PREFIX.$storeId);
    }

    /**
     * Assert that the given store is active, throwing otherwise.
     *
     * This performs the cached model-layer check. Transactional services (`SaleInvoiceService`,
     * `PurchaseInvoiceService`, `InventoryService`, `CashShiftService`, `SafeDeletionService`)
     * additionally acquire a pessimistic `sharedLock()` on the `stores` row inside their DB
     * transaction to prevent concurrent close-vs-write race conditions.
     *
     * @param  int  $storeId  Primary key of the store to verify.
     *
     * @throws DeletionException When the store is inactive or does not exist.
     */
    public static function assertStoreIsActive(int $storeId): void
    {
        if (! self::isStoreActive($storeId)) {
            throw DeletionException::inactiveStoreOperationNotAllowed();
        }
    }

    /**
     * Determine whether an existing record is frozen from edits/toggles because its owning
     * store is inactive.
     *
     * Mirrors {@see self::guardUpdatingModel()}:
     * - Returns `false` for `null`, `Store` (the store being managed itself), `User`
     *   (existing closed-store staff remain editable/deactivatable for offboarding), and
     *   records without a `store_id` (e.g., company-wide shared entities).
     * - Uses the already-loaded `store` relation when eager-loaded (0 extra queries), and
     *   otherwise falls back to {@see self::isStoreActive()} (per-request hidden `Context`
     *   cache) so callers that omit `->with('store')` still avoid N+1 queries.
     */
    public static function isRecordFrozenByClosedStore(?Model $record): bool
    {
        if ($record === null || $record instanceof User || $record instanceof Store) {
            return false;
        }

        $storeId = self::normalizeStoreId($record->getAttribute('store_id'));

        if ($storeId === null) {
            return false;
        }

        if ($record->relationLoaded('store')) {
            $store = $record->getRelation('store');

            return ! ($store instanceof Store && $store->is_active);
        }

        return ! self::isStoreActive($storeId);
    }

    /**
     * Guard Eloquent's `creating` event once per `INSERT`, after `BelongsToStore` auto-fills
     * `store_id`. Handles both `User` and all non-`User` store-owned models.
     *
     * @param  Model  $model  The model currently being created.
     *
     * @throws DeletionException When the resolved `store_id` belongs to an inactive store.
     */
    public static function guardCreatingModel(Model $model): void
    {
        if (self::isBypassed()) {
            return;
        }

        $storeId = self::normalizeStoreId($model->getAttribute('store_id'));

        if ($storeId !== null) {
            self::assertStoreIsActive($storeId);
        }
    }

    /**
     * Guard Eloquent's `updating` event once per `UPDATE` against writes targeting inactive
     * stores and unauthorized `store_id` reassignment on non-`User` store-owned records.
     *
     * Because this only fires on `updating` (existing persisted rows), `$model->exists` is
     * guaranteed `true` and `getOriginal('store_id')` always reflects the stored owner.
     *
     * @param  Model  $model  The existing model currently being updated.
     *
     * @throws DeletionException When the update violates frozen-store or immutability rules.
     */
    public static function guardUpdatingModel(Model $model): void
    {
        if (self::isBypassed()) {
            return;
        }

        $currentStoreId = self::normalizeStoreId($model->getAttribute('store_id'));
        $originalStoreId = self::normalizeStoreId($model->getOriginal('store_id'));

        if ($model instanceof User) {
            self::guardUserUpdate($model, $originalStoreId, $currentStoreId);

            return;
        }

        self::guardStoreOwnedRecordUpdate($originalStoreId, $currentStoreId);
    }

    /**
     * Guard a store-owned child model (without its own `store_id` column) on `saving` by
     * verifying its parent record is accessible within the active tenant/store scopes and
     * belongs to an active store.
     *
     * Respects the parent model's global scopes (`BelongsToCompany` / `BelongsToStore`) and
     * fails closed with `unauthorizedManagement()` if the parent is missing or inaccessible.
     *
     * @param  Model  $child  The child model currently being saved.
     * @param  BelongsTo<covariant Model, covariant Model>  $parentRelation  Relation pointing to the store-owned parent.
     *
     * @throws DeletionException When the parent is inaccessible or belongs to an inactive store.
     */
    public static function guardChildModel(Model $child, BelongsTo $parentRelation): void
    {
        if (self::isBypassed()) {
            return;
        }

        $parentId = $child->getAttribute($parentRelation->getForeignKeyName());

        if ($parentId === null) {
            return;
        }

        $storeId = $parentRelation->getRelated()
            ->newQuery()
            ->whereKey($parentId)
            ->value('store_id');

        if ($storeId === null) {
            throw DeletionException::unauthorizedManagement();
        }

        self::assertStoreIsActive((int) $storeId);
    }

    /**
     * Enforce active-store rules when updating an existing `User` model while keeping
     * forced logout and offboarding possible.
     *
     * Branches:
     * 1. `remember_token`-only updates: always allowed so forced logout can cycle the token
     *    immediately after a store or account is deactivated.
     * 2. Editing an existing closed-store user without changing `store_id`: allowed so admins
     *    can update details or deactivate/offboard staff while a store is closed.
     * 3. Changing `store_id`: both the non-null source store and non-null destination store
     *    must be active.
     *
     * (New `User` creation is handled by {@see self::guardCreatingModel()}.)
     *
     * @param  User  $user  The existing user model being updated.
     * @param  int|null  $originalStoreId  Persisted `store_id` prior to this update.
     * @param  int|null  $currentStoreId  Incoming `store_id` being saved.
     *
     * @throws DeletionException When moving a user to/from an inactive store.
     */
    private static function guardUserUpdate(User $user, ?int $originalStoreId, ?int $currentStoreId): void
    {
        if (self::isRememberTokenOnlyUpdate($user)) {
            return;
        }

        if ($user->isDirty('store_id')) {
            if ($originalStoreId !== null && $originalStoreId !== $currentStoreId) {
                self::assertStoreIsActive($originalStoreId);
            }

            if ($currentStoreId !== null) {
                self::assertStoreIsActive($currentStoreId);
            }
        }
    }

    /**
     * Guard updating a non-`User` store-owned record in two clear steps:
     * 1. Reject any attempt to change `store_id` on an existing record.
     * 2. Verify the record's single store is active before allowing the update.
     *
     * @param  int|null  $originalStoreId  Persisted `store_id` prior to this update.
     * @param  int|null  $currentStoreId  Incoming `store_id` being saved.
     *
     * @throws DeletionException When reassigning `store_id` or updating under an inactive store.
     */
    private static function guardStoreOwnedRecordUpdate(?int $originalStoreId, ?int $currentStoreId): void
    {
        self::assertStoreWasNotChanged($originalStoreId, $currentStoreId);

        if ($currentStoreId !== null) {
            self::assertStoreIsActive($currentStoreId);
        }
    }

    /**
     * Reject attempts to reassign `store_id` on an existing non-`User` store-owned record.
     *
     * Why enforce `store_id` immutability here when Filament Edit forms disable the dropdown?
     * UI disabling is presentation-level only (the same reason `ON DELETE RESTRICT` backs up
     * hidden Delete buttons). Enforcing it once in this guard protects all 15 non-`User`
     * store-owned models and future features by:
     * 1. Preventing silent cross-store data corruption if a future form/action/service omits
     *    `->disabled()` or calls `update(['store_id' => ...])`, which would split a record (e.g.
     *    a `Product`) from its variants, movements, category, and invoice items.
     * 2. Blocking tampered Livewire/HTTP payloads (especially `->dehydrated(true)` fields or
     *    custom actions).
     * 3. Closing the "escape a closed store" bypass (`Inactive Store A -> Active Store B`) by
     *    checking `$originalStoreId` before `$currentStoreId`.
     *
     * Checks original and incoming stores *before* throwing `unauthorizedManagement()` so any
     * attempt touching a closed store consistently throws `inactiveStoreOperationNotAllowed()`.
     *
     * @param  int|null  $originalStoreId  Persisted `store_id` prior to this update.
     * @param  int|null  $currentStoreId  Incoming `store_id` being saved.
     *
     * @throws DeletionException When `store_id` changed on an existing record.
     */
    private static function assertStoreWasNotChanged(?int $originalStoreId, ?int $currentStoreId): void
    {
        if ($originalStoreId === null || $originalStoreId === $currentStoreId) {
            return;
        }

        self::assertStoreIsActive($originalStoreId);

        if ($currentStoreId !== null) {
            self::assertStoreIsActive($currentStoreId);
        }

        throw DeletionException::unauthorizedManagement();
    }

    /**
     * Detect `SessionGuard::cycleRememberToken()` updates triggered during forced logout.
     *
     * Strips `updated_at` before inspecting dirty keys because Eloquent may mark the timestamp
     * dirty alongside `remember_token` (or on a no-op save).
     */
    private static function isRememberTokenOnlyUpdate(User $user): bool
    {
        $dirty = $user->getDirty();
        unset($dirty['updated_at']);

        return $dirty === [] || array_keys($dirty) === ['remember_token'];
    }

    /**
     * Cast non-null `store_id` values to `int` while preserving `null` for unscoped records.
     */
    private static function normalizeStoreId(mixed $storeId): ?int
    {
        return $storeId !== null ? (int) $storeId : null;
    }
}
