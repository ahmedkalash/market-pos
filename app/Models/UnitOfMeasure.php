<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

class UnitOfMeasure extends Model
{
    use BelongsToCompany, BelongsToStore, HasFactory;

    protected $table = 'units_of_measure';

    public const int MAX_ALLOWED_DECIMALS = 3;

    /** @var list<string> */
    protected $fillable = [
        'company_id',
        'store_id',
        'name_en',
        'name_ar',
        'abbreviation_en',
        'abbreviation_ar',
        'allow_decimals',
        'allowed_decimals',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'allow_decimals' => 'boolean',
            'allowed_decimals' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(static function (self $uom): void {
            if (! $uom->allow_decimals) {
                $uom->allowed_decimals = 0;

                return;
            }

            $decimals = (int) $uom->allowed_decimals;
            if ($decimals < 1 || $decimals > self::MAX_ALLOWED_DECIMALS) {
                throw new InvalidArgumentException(
                    'allowed_decimals must be between 1 and '.self::MAX_ALLOWED_DECIMALS.' when allow_decimals is enabled.'
                );
            }
        });
    }

    /**
     * Return the active decimal precision for this unit (0 when decimals are disabled).
     */
    public function getEffectiveAllowedDecimals(): int
    {
        return $this->allow_decimals ? (int) $this->allowed_decimals : 0;
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return HasMany<ProductVariant, $this>
     */
    public function productVariants(): HasMany
    {
        return $this->hasMany(ProductVariant::class, 'uom_id');
    }

    public function name(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->{lang_suffix('name')},
        );
    }
}
