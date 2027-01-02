<?php

namespace App\Models\Concerns;

use App\Exceptions\DeletionException;
use App\Models\Store;
use App\Support\ActiveStoreGuard;
use Closure;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trait for models owned by a specific store within a company.
 *
 * Provides three responsibilities automatically on boot:
 * 1. Global `'store'` query scope — restricts Store-Level users to their own `store_id`.
 *    Bypassed when unauthenticated (CLI/jobs/tests) and for Super Admins or Company-Level users.
 * 2. Auto-fill on `creating` — assigns the authenticated Store-Level user's `store_id` when
 *    omitted, guarded against copying a `store_id` onto a record owned by another company.
 * 3. Frozen-store write protection and `store_id` immutability — delegates to
 *    {@see ActiveStoreGuard} once on `creating` (after auto-fill) and once on `updating`.
 */
trait BelongsToStore
{
    /**
     * Register the `'store'` global scope and frozen-store lifecycle hooks.
     *
     * All closures are declared `static` for Laravel Octane safety (no `$this` capture).
     */
    public static function bootBelongsToStore(): void
    {
        static::addGlobalScope('store', static function (Builder $query): void {
            if (! auth()->hasUser()) {
                return;
            }

            $user = auth()->user();

            // Skip scoping for Super Admins and Company Level users
            if ($user->isSuperAdmin() || $user->isCompanyLevel()) {
                return;
            }

            $query->where((new static)->getTable().'.store_id', $user->store_id);
        });

        static::creating(/**
         * @throws DeletionException
         */ static function (Model $model): void {
            // Auto-fill must run before guardCreatingModel() so omitted `store_id` values are validated.
            self::assignStoreFromAuthenticatedUser($model);
            ActiveStoreGuard::guardCreatingModel($model);
        });

        static::updating(/**
         * @throws DeletionException
         */ static function (Model $model): void {
            ActiveStoreGuard::guardUpdatingModel($model);
        });
    }

    /**
     * Auto-fill `store_id` for store-level users without copying it across companies.
     *
     * If the model already specifies a `company_id` belonging to a different company than the
     * authenticated user, `store_id` is left untouched to prevent cross-company leakage.
     * Models without a `company_id` attribute (or before `BelongsToCompany` fills it) evaluate
     * to `null` and still receive the user's `store_id`.
     */
    private static function assignStoreFromAuthenticatedUser(Model $model): void
    {
        if (! auth()->hasUser() || $model->store_id) {
            return;
        }

        $user = auth()->user();
        $modelCompanyId = $model->getAttribute('company_id');

        if (
            $user->store_id
            && ($modelCompanyId === null || (int) $modelCompanyId === (int) $user->company_id)
        ) {
            $model->store_id = $user->store_id;
        }
    }

    /**
     * Execute a callback with the frozen-store write guard temporarily bypassed.
     *
     * Thin convenience wrapper around {@see ActiveStoreGuard::withoutGuard()}.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function withoutActiveStoreGuard(Closure $callback): mixed
    {
        return ActiveStoreGuard::withoutGuard($callback);
    }

    /**
     * Store that owns this record.
     *
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * Scope a query to records belonging to the specified store ID.
     *
     * Fails closed with an empty key match (`0 = 1`) when `$storeId` is `null` or empty
     * so callers can never accidentally leak records across stores.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    #[Scope]
    public function filterByStore(Builder $query, ?int $storeId): Builder
    {
        if (! $storeId) {
            return $query->whereKey([]);
        }

        return $query->where($query->qualifyColumn('store_id'), $storeId);
    }
}
