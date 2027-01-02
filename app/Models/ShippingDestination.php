<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToStore;
use App\Models\Concerns\HasActiveStatus;
use Database\Factories\ShippingDestinationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ShippingDestination extends Model
{
    /** @use HasFactory<ShippingDestinationFactory> */
    use BelongsToCompany, BelongsToStore, HasActiveStatus, HasFactory;

    protected $fillable = [
        'company_id',
        'store_id',
        'name',
        'cost',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'cost' => 'decimal:2',
    ];

    public function isEffectivelyActive(): bool
    {
        return $this->isActive() && (bool) ($this->store?->is_active ?? false);
    }

    protected function applyEffectiveActiveConstraints(Builder $query): void
    {
        $query->whereHas('store', static fn (Builder $store): Builder => $store->where('is_active', true));
    }
}
