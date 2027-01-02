<?php

namespace App\Models;

use App\Actions\SeedDefaultStoreCatalogSettingsAction;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasActiveStatus;
use App\Models\Concerns\HasLocalizedName;
use App\Support\ActiveStoreGuard;
use Database\Factories\StoreFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Store extends Model implements HasMedia
{
    /** @use HasFactory<StoreFactory> */
    use BelongsToCompany, HasActiveStatus, HasFactory, HasLocalizedName, InteractsWithMedia;

    /**
     * Register model lifecycle hooks for cache invalidation and default store seeding.
     *
     * - `saved` / `deleted`: Invalidate this store's per-request hidden `Context` cache entry
     *   (`store_active:{id}`) via {@see ActiveStoreGuard::forget()} so mid-request or mid-test
     *   changes (such as flipping `is_active` or deleting the store) take effect immediately
     *   instead of serving stale status.
     * - `created`: Run {@see SeedDefaultStoreCatalogSettingsAction} to seed default units of
     *   measure and attributes for the newly created store.
     */
    protected static function booted(): void
    {
        // Clear only this store's cached active status so subsequent guard checks re-query the DB.
        static::saved(static function (Store $store): void {
            ActiveStoreGuard::forget((int) $store->id);
        });

        static::deleted(static function (Store $store): void {
            ActiveStoreGuard::forget((int) $store->id);
        });

        static::created(static function (Store $store): void {
            app(SeedDefaultStoreCatalogSettingsAction::class)->execute($store);
        });
    }

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'name_en',
        'name_ar',
        'address',
        'phone',
        'whatsapp_number',
        'email',
        'working_hours',
        'is_active',
        'pos_require_open_shift',
        'back_office_require_open_shift',
        'receipt_header',
        'receipt_footer',
        'receipt_show_logo',
        'receipt_show_vat_number',
        'receipt_show_address',
        'timezone',
        'locale',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'working_hours' => 'array',
            'is_active' => 'boolean',
            'pos_require_open_shift' => 'boolean',
            'back_office_require_open_shift' => 'boolean',
            'receipt_show_logo' => 'boolean',
            'receipt_show_vat_number' => 'boolean',
            'receipt_show_address' => 'boolean',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('images')
            ->useDisk('public');
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')
            ->width(300)
            ->height(300)
            ->nonQueued();
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * @return HasMany<CashShift, $this>
     */
    public function cashShifts(): HasMany
    {
        return $this->hasMany(CashShift::class);
    }

    public function requiresPosOpenShift(): bool
    {
        return (bool) $this->pos_require_open_shift;
    }

    public function requiresBackOfficeOpenShift(): bool
    {
        return (bool) $this->back_office_require_open_shift;
    }

    public function getSetting(string $key)
    {
        return $this->getAttribute($key);
    }

    public function getResolvedWhatsappNumber(): ?string
    {
        return $this->getSetting('whatsapp_number');
    }

    public function getResolvedReceiptHeader(): ?string
    {
        return $this->getSetting('receipt_header');
    }

    public function getResolvedReceiptFooter(): ?string
    {
        return $this->getSetting('receipt_footer');
    }

    public function shouldShowLogo(): bool
    {
        return (bool) $this->getSetting('receipt_show_logo');
    }

    public function shouldShowAddress(): bool
    {
        return (bool) $this->getSetting('receipt_show_address');
    }

    public function getResolvedTimezone(): string
    {
        return $this->getSetting('timezone') ?? config('app.timezone');
    }

    public function getResolvedLocale(): string
    {
        if (! is_bilingual_enabled()) {
            return 'ar';
        }

        return $this->getSetting('locale') ?? config('app.locale');
    }
}
