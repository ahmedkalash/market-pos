<?php

namespace App\Models;

use App\Services\BarcodeLookupService;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductBarcode extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'product_variant_id',
        'barcode',
    ];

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
