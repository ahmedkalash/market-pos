<?php

namespace App\Filament\Forms\Components;

use App\Contracts\CompanyWideSharedEntity;
use App\Support\ActiveStoreGuard;
use Closure;
use Filament\Forms\Components\Toggle;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Reusable, Octane-safe Filament form toggle for `is_active`.
 *
 * Centralizes active-status form governance across catalog, partner, `Store`, and `User` forms:
 * - Overrides {@see self::isHidden()} and {@see self::isDehydrated()} directly (instead of
 *   registering `$this->hidden()` inside `setUp()`) so caller chaining such as
 *   `visibleOn('create')` or `hiddenOn('edit')` composes cleanly without weakening protection
 *   against forged Livewire payloads from store-level users.
 * - Captures caller-supplied helper text in `$baseHelperText` so the localized "Store Closed"
 *   explanation always takes precedence when editing a record owned by an inactive store.
 * - Disables itself when editing a record whose owning store is closed (exempting `Store` and
 *   `User` records; see {@see ActiveStoreGuard::isRecordFrozenByClosedStore()}).
 */
class SafeActiveToggle extends Toggle
{
    /**
     * Whether toggling is restricted to Company-Level users (Super Admin / Company Admin).
     */
    protected bool | Closure $isCompanyLevelOnly = false;

    /**
     * Caller-provided helper text, deferred so closed-store helper text can override it.
     */
    protected string | Htmlable | Closure | null $baseHelperText = null;

    /**
     * Default the field name to `'is_active'` when omitted from `make()`.
     */
    public static function getDefaultName(): ?string
    {
        return 'is_active';
    }

    /**
     * Restrict visibility and dehydration of this toggle to Company-Level users.
     */
    public function companyLevelOnly(bool | Closure $condition = true): static
    {
        $this->isCompanyLevelOnly = $condition;

        return $this;
    }

    /**
     * Store custom helper text without bypassing the closed-store helper text override.
     */
    public function helperText(string | Htmlable | Closure | null $text): static
    {
        $this->baseHelperText = $text;

        return $this;
    }

    /**
     * Configure default label, state, layout, and closed-store-aware helper text.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('app.is_active'));
        $this->default(true);
        $this->inline(false);

        parent::helperText(function (?Model $record = null): string | Htmlable | null {
            if (ActiveStoreGuard::isRecordFrozenByClosedStore($record)) {
                return __('deletion.store_closed_toggle_helper');
            }

            if ($this->baseHelperText !== null) {
                return $this->evaluate($this->baseHelperText);
            }

            return __('deletion.safe_active_toggle_helper');
        });
    }

    /**
     * Hide the toggle when restricted from the current user while preserving caller rules.
     */
    public function isHidden(): bool
    {
        if ($this->isRestrictedFromCurrentUser($this->getRecord())) {
            return true;
        }

        return parent::isHidden();
    }

    /**
     * Skip dehydrating `is_active` when restricted so crafted requests cannot mutate it.
     */
    public function isDehydrated(): bool
    {
        if ($this->isRestrictedFromCurrentUser($this->getRecord())) {
            return false;
        }

        return parent::isDehydrated();
    }

    /**
     * Disable the toggle when editing a record owned by a closed store.
     */
    public function isDisabled(): bool
    {
        if (ActiveStoreGuard::isRecordFrozenByClosedStore($this->getRecord())) {
            return true;
        }

        return parent::isDisabled();
    }

    /**
     * Check whether the authenticated user is blocked from changing this toggle.
     */
    private function isRestrictedFromCurrentUser(?Model $record): bool
    {
        return $this->isRestrictedToCompanyLevel($record) && (Auth::user()?->isStoreLevel() ?? true);
    }

    /**
     * Check whether this toggle applies to a company-level-only field or shared entity.
     */
    private function isRestrictedToCompanyLevel(?Model $record): bool
    {
        if ((bool) $this->evaluate($this->isCompanyLevelOnly)) {
            return true;
        }

        $modelClass = $record !== null ? $record::class : $this->getModel();

        return is_string($modelClass) && is_a($modelClass, CompanyWideSharedEntity::class, true);
    }
}
