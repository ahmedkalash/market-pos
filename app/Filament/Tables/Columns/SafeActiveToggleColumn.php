<?php

namespace App\Filament\Tables\Columns;

use App\Contracts\CompanyWideSharedEntity;
use App\Exceptions\DeletionException;
use App\Models\Store;
use App\Models\User;
use App\Services\SafeDeletionService;
use App\Support\ActiveStoreGuard;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\ToggleColumn;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Reusable, Octane-safe Filament table toggle column for `is_active`.
 *
 * Enforces:
 * - Authorization: an explicit `permission()` check takes precedence over the default policy
 *   check (`$user->can('update', $record)`).
 * - Company-Level locks: store-level users cannot toggle `CompanyWideSharedEntity` models
 *   (`Brand`, `Customer`, `Vendor`) or `Store`.
 * - Frozen-store protection: records owned by an inactive store are locked with a localized
 *   tooltip via {@see ActiveStoreGuard::isRecordFrozenByClosedStore()} (eager-loaded `store`
 *   uses 0 queries; unloaded falls back to per-request cached `ActiveStoreGuard::isStoreActive()`).
 * - Extensibility: overrides {@see self::isDisabled()} and {@see self::getTooltip()} directly
 *   (instead of registering `$this->disabled()` / `$this->tooltip()` inside `setUp()`) so
 *   caller-supplied `->disabled()` / `->tooltip()` compose with—and cannot accidentally
 *   overwrite—built-in authorization, company-level, and closed-store governance.
 * - Safe updates: delegates toggling to `SafeDeletionService::activate()` / `deactivate()`,
 *   catches `DeletionException` to display a danger toast, and returns the fresh DB state so
 *   rejected toggles snap back automatically in the table UI.
 */
class SafeActiveToggleColumn extends ToggleColumn
{
    /**
     * Optional explicit permission name overriding the default `'update'` policy check.
     */
    protected ?string $permission = null;

    /**
     * Default the column attribute name to `'is_active'` when omitted from `make()`.
     */
    public static function getDefaultName(): ?string
    {
        return 'is_active';
    }

    /**
     * Override the default `'update'` policy check with a specific permission string.
     */
    public function permission(?string $permission): static
    {
        $this->permission = $permission;

        return $this;
    }

    /**
     * Configure default label, sorting, disabled guards, tooltip, and safe toggle callback.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('app.is_active'));
        $this->sortable();

        // Static closure for Octane safety; delegates mutations to SafeDeletionService and
        // returns the persisted value so rejected toggles snap back cleanly in the UI.
        $this->updateStateUsing(static function (SafeActiveToggleColumn $column, Model $record, mixed $state): bool {
            $actor = Auth::user();

            try {
                if ((bool) $state) {
                    SafeDeletionService::make()->activate($record, $actor);
                } else {
                    SafeDeletionService::make()->deactivate($record, $actor);
                }
            } catch (DeletionException $e) {
                Notification::make()
                    ->danger()
                    ->title($e->getTitle())
                    ->body($e->getMessage())
                    ->send();
            }

            return (bool) $record->fresh()?->getAttribute($column->getName());
        });
    }

    /**
     * Disable the toggle when built-in governance locks it, while composing with caller rules.
     */
    public function isDisabled(): bool
    {
        if ($this->isLockedByGovernance($this->resolveModelRecord())) {
            return true;
        }

        return parent::isDisabled();
    }

    /**
     * Always explain closed-store locks, falling back to any caller-supplied tooltip otherwise.
     */
    public function getTooltip(mixed $state = null): string | Htmlable | null
    {
        if (ActiveStoreGuard::isRecordFrozenByClosedStore($this->resolveModelRecord())) {
            return __('deletion.store_closed_toggle_tooltip');
        }

        return parent::getTooltip($state);
    }

    /**
     * Determine whether built-in authorization, company-level, or closed-store rules lock the row.
     */
    private function isLockedByGovernance(?Model $record): bool
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return true;
        }

        // Explicit ->permission() overrides the default model policy 'update' check.
        if ($this->permission !== null) {
            if (! $user->can($this->permission)) {
                return true;
            }
        } elseif ($record !== null && ! $user->can('update', $record)) {
            return true;
        }

        $modelClass = $record !== null ? $record::class : $this->getTable()?->getModel();

        if (
            $user->isStoreLevel()
            && is_string($modelClass)
            && (
                is_a($modelClass, CompanyWideSharedEntity::class, true)
                || is_a($modelClass, Store::class, true)
            )
        ) {
            return true;
        }

        return ActiveStoreGuard::isRecordFrozenByClosedStore($record);
    }

    /**
     * Narrow Filament's column record (which may be an array row) to an Eloquent model or null.
     */
    private function resolveModelRecord(): ?Model
    {
        $record = $this->getRecord();

        return $record instanceof Model ? $record : null;
    }
}
