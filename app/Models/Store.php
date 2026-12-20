<?php

namespace App\Models;

use App\Actions\SeedDefaultStoreCatalogSettingsAction;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasActiveScope;
use Database\Factories\StoreFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Store extends Model implements HasMedia
{
    /** @use HasFactory<StoreFactory> */
    use BelongsToCompany, HasActiveScope, HasFactory, InteractsWithMedia;

    protected static function booted(): void
    {
        static::created(function (Store $store) {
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

    public function shouldShowVatNumber(): bool
    {
        return (bool) $this->getSetting('receipt_show_vat_number');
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
        return $this->getSetting('locale') ?? config('app.locale');
    }

    /**
     * Get the localized store name.
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->{lang_suffix('name')},
        );
    }
}
