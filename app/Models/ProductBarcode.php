<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToStore;
use App\Services\BarcodeLookupService;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductBarcode extends Model
{
    use BelongsToCompany, BelongsToStore;

    /** @var list<string> */
    protected $fillable = [
        'company_id',
        'store_id',
        'product_variant_id',
        'barcode',
    ];

    protected static function booted(): void
    {
        static::creating(static function (ProductBarcode $barcode): void {
            if ($barcode->product_variant_id) {
                $variant = $barcode->relationLoaded('productVariant')
                    ? $barcode->productVariant
                    : ProductVariant::query()->find($barcode->product_variant_id, ['id', 'company_id', 'store_id']);

                if ($variant) {
                    $barcode->company_id = $variant->company_id;
                    $barcode->store_id = $variant->store_id;
                }
            }
        });
    }

    /**
     * Normalize barcodes on assignment so stored values always match POS lookup normalization.
     */
    protected function barcode(): Attribute
    {
        return Attribute::make(
            set: static fn (?string $value): ?string => $value !== null
                ? BarcodeLookupService::make()->normalize($value)
                : null,
        );
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }
}
