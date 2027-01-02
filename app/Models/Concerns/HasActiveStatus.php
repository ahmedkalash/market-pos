<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reusable read/query active-status helpers and scopes for models with an `is_active` column.
 *
 * Intentionally read/query-only: state mutations (`activate` / `deactivate`) must go through
 * `SafeDeletionService` so open-shift checks, last-admin protection, session revocation, and
 * `sharedLock()` store guards are always enforced transactionally.
 *
 * Supports the lossless multi-level "effective active" architecture: deactivating a parent
 * (`Store` or `Product`) never mutates child `is_active` flags, so each child's original
 * active state is preserved automatically when the parent is reactivated.
 *
 * Hierarchy tiers:
 * - 1-level entities (`Store`, `Brand`, `Customer`, `Vendor`, `Company`, `Plan`) inherit the
 *   default implementations here, relying solely on their own `is_active` column.
 * - 2-level store-owned entities (`Product`, `ProductCategory`, `ShippingDestination`,
 *   `InvoiceExtraItemPreset`, `User`) and 3-level entities (`ProductVariant`) override
 *   {@see self::isEffectivelyActive()} and {@see self::applyEffectiveActiveConstraints()}.
 */
trait HasActiveStatus
{
    /**
     * Determine whether this record's own persisted `is_active` column is `true`.
     */
    public function isActive(): bool
    {
        return (bool) $this->is_active;
    }

    /**
     * Determine whether this record's own persisted `is_active` column is `false`.
     */
    public function isInactive(): bool
    {
        return ! $this->isActive();
    }

    /**
     * Determine whether this record is effectively active.
     *
     * 1-level entities rely directly on their own `is_active` flag; 2-level and 3-level
     * models override this to include ancestor active status without mutating persisted flags.
     */
    public function isEffectivelyActive(): bool
    {
        return $this->isActive();
    }

    /**
     * Determine whether this record is effectively inactive (itself or an ancestor is inactive).
     */
    public function isEffectivelyInactive(): bool
    {
        return ! $this->isEffectivelyActive();
    }

    /**
     * Scope a query to records whose own `is_active` column is `true`.
     *
     * Qualifies column names so the scope stays unambiguous inside joins, and supports
     * `$includeId` to retain an already-assigned historical foreign key on Edit forms
     * without exposing other inactive options.
     *
     * @param  Builder<$this>  $query
     * @param  int|null  $includeId  Optional record ID to include even when inactive.
     * @return Builder<$this>
     */
    #[Scope]
    public function active(Builder $query, ?int $includeId = null): Builder
    {
        return $query->where(function (Builder $q) use ($includeId): void {
            $q->where($this->qualifyColumn('is_active'), true);

            if ($includeId !== null) {
                $q->orWhere($this->getQualifiedKeyName(), $includeId);
            }
        });
    }

    /**
     * Scope a query to records whose own `is_active` column is `false`.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    #[Scope]
    public function inactive(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('is_active'), false);
    }

    /**
     * Scope a query to effectively active records, optionally retaining a specific ID.
     *
     * Centralizes the outer `is_active = true` and optional `$includeId` wrapper once using
     * the {@see self::applyEffectiveActiveConstraints()} template-method hook.
     *
     * @param  Builder<$this>  $query
     * @param  int|null  $includeId  Optional record ID to keep selectable even when inactive.
     * @return Builder<$this>
     */
    #[Scope]
    public function effectivelyActive(Builder $query, ?int $includeId = null): Builder
    {
        return $query->where(function (Builder $q) use ($includeId): void {
            $q->where(function (Builder $active): void {
                $active->where($this->qualifyColumn('is_active'), true);
                $this->applyEffectiveActiveConstraints($active);
            });

            if ($includeId !== null) {
                $q->orWhere($this->getQualifiedKeyName(), $includeId);
            }
        });
    }

    /**
     * Apply ancestor active constraints inside {@see self::effectivelyActive()}.
     *
     * Default no-op for 1-level entities; multi-level models override this to add
     * `whereHas()` constraints for their parent records (e.g., `store`, `product`).
     *
     * @param  Builder<$this>  $query
     */
    protected function applyEffectiveActiveConstraints(Builder $query): void {}
}
