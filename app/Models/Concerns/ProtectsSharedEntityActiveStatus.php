<?php

namespace App\Models\Concerns;

use App\Contracts\CompanyWideSharedEntity;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Enforces that store-level users cannot create inactive company-wide shared entities
 * or modify their `is_active` status during updates, across all entry points (Filament,
 * POS RPCs, modals, or direct Eloquent writes).
 *
 * @require-implements CompanyWideSharedEntity
 */
trait ProtectsSharedEntityActiveStatus
{
    protected static function bootProtectsSharedEntityActiveStatus(): void
    {
        static::creating(static function (Model $model): void {
            $user = Auth::user();

            if ($user instanceof User && $user->isStoreLevel()) {
                $model->setAttribute('is_active', true);
            }
        });

        static::updating(static function (Model $model): void {
            $user = Auth::user();

            if ($user instanceof User && $user->isStoreLevel() && $model->isDirty('is_active')) {
                $model->setAttribute('is_active', $model->getOriginal('is_active'));
            }
        });
    }
}
