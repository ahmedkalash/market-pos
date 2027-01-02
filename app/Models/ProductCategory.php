<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToStore;
use App\Models\Concerns\HasActiveStatus;
use App\Models\Concerns\HasLocalizedName;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Staudenmeir\LaravelAdjacencyList\Eloquent\HasRecursiveRelationships;

class ProductCategory extends Model implements HasMedia
{
    use BelongsToCompany, BelongsToStore, HasActiveStatus, HasFactory, HasLocalizedName, HasRecursiveRelationships, InteractsWithMedia;

    protected $fillable = [
        'company_id',
        'store_id',
        'parent_id',
        'name_en',
        'name_ar',
        'description_en',
        'description_ar',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('image')
            ->singleFile()
            ->useDisk('public');
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')
            ->width(300)
            ->height(300)
            ->nonQueued();
    }

    public function enableCycleDetection(): bool
    {
        return true;
    }

    public function isEffectivelyActive(): bool
    {
        return $this->isActive() && (bool) ($this->store?->is_active ?? false);
    }

    protected function applyEffectiveActiveConstraints(Builder $query): void
    {
        $query->whereHas('store', static fn (Builder $store): Builder => $store->where('is_active', true));
    }
}
