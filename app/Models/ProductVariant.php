<?php

namespace App\Models;

use App\Enums\PriceType;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToStore;
use App\Models\Concerns\HasActiveStatus;
use App\Models\Concerns\HasLocalizedName;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductVariant extends Model
{
    use BelongsToCompany, BelongsToStore, HasActiveStatus, HasFactory, HasLocalizedName;

    /** @var list<string> */
    protected $fillable = [
        'company_id',
        'store_id',
        'product_id',
        'uom_id',
        'name_en',
        'name_ar',
        'retail_price',
        'retail_is_price_negotiable',
        'min_retail_price',
        'purchase_price',
        'wholesale_enabled',
        'wholesale_price',
        'wholesale_is_price_negotiable',
        'min_wholesale_price',
        'wholesale_qty_threshold',
        'quantity',
        'low_stock_threshold',
        'low_stock_alert_fired',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'retail_price' => 'decimal:2',
            'min_retail_price' => 'decimal:2',
            'retail_is_price_negotiable' => 'boolean',
            'purchase_price' => 'decimal:2',
            'wholesale_enabled' => 'boolean',
            'wholesale_price' => 'decimal:2',
            'wholesale_is_price_negotiable' => 'boolean',
            'min_wholesale_price' => 'decimal:2',
            'wholesale_qty_threshold' => 'decimal:3',
            'quantity' => 'decimal:3',
            'low_stock_threshold' => 'decimal:3',
            'low_stock_alert_fired' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<UnitOfMeasure, $this>
     */
    public function unitOfMeasure(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'uom_id');
    }

    /**
     * @return HasMany<ProductBarcode, $this>
     */
    public function barcodes(): HasMany
    {
        return $this->hasMany(ProductBarcode::class);
    }

    /**
     * @return BelongsToMany<AttributeValue, $this>
     */
    public function attributeValues(): BelongsToMany
    {
        return $this->belongsToMany(AttributeValue::class, 'variant_attribute_value');
    }

    public function isLowStock(): bool
    {
        if ($this->low_stock_threshold === null) {
            return false;
        }

        return $this->quantity <= $this->low_stock_threshold;
    }

    /**
     * @return HasMany<InventoryMovement, $this>
     */
    public function inventoryMovements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class, 'variant_id');
    }

    public function hasWholesaleQtyThreshold(): bool
    {
        return $this->wholesale_enabled && $this->wholesale_qty_threshold > 0;
    }

    /**
     * Determine if the price is negotiable based on the selected price type.
     */
    public function isPriceNegotiable(PriceType $priceType): bool
    {
        return $priceType == PriceType::Wholesale
            ? $this->wholesale_is_price_negotiable
            : $this->retail_is_price_negotiable;
    }

    /**
     * Get the base (default) price for the selected price type.
     */
    public function getBasePrice(PriceType $priceType): float
    {
        return (float) ($priceType == PriceType::Wholesale
            ? $this->wholesale_price
            : $this->retail_price);
    }

    /**
     * Get the absolute minimum allowed price based on the selected price type.
     */
    public function getMinimumAllowedPrice(PriceType $priceType): float
    {
        if (! $this->isPriceNegotiable($priceType)) {
            return $this->getBasePrice($priceType);
        }

        return (float) ($priceType == PriceType::Wholesale
            ? $this->min_wholesale_price
            : $this->min_retail_price);
    }

    #[Scope]
    public function whereNameLike($query, string $name)
    {
        return $query->where(static function ($q) use ($name): void {
            $q->where('name_en', 'like', "%{$name}%")
                ->orWhere('name_ar', 'like', "%{$name}%");
        });
    }

    #[Scope]
    protected function fullNameSearch($query, string $name)
    {
        return $query
            ->where(function ($query) use ($name) {
                $query->whereNameLike($name)
                    ->orWhereHas('product', function ($q) use ($name) {
                        $q->whereNameLike($name);
                    });
            });
    }

    /**
     * Get the full qualified variant name like: "{$productName} - {$variantName}".
     */
    protected function fullQualifiedName(): Attribute
    {
        $productName = $this->product?->name ?? __('app.unknown_product');
        $variantName = $this->name ?? __('app.unknown_product');
        $fullName = "{$productName} - {$variantName}";

        return Attribute::make(
            get: fn () => $fullName,
        );
    }

    /**
     * Get all barcodes associated with this variant as a delimited string.
     *
     * @param  string  $separator  The string to use to join the barcodes. Defaults to ', '.
     */
    public function getAllBarcodesAsString(string $separator = ', '): string
    {
        return $this->barcodes->pluck('barcode')->implode($separator);
    }

    /**
     * Get all barcodes associated with this variant as an array.
     *
     * @return array<int, string>
     */
    public function getAllBarcodesAsArray(): array
    {
        return $this->barcodes->pluck('barcode')->toArray();
    }

    #[Scope]
    public function filterByCategory($query, int $categoryId)
    {
        return $query->whereHas('product', function (Builder $q) use ($categoryId) {
            $q->where('category_id', $categoryId);
        });
    }

    /**
     * Determine whether the variant, its parent product, and its store are all active.
     */
    public function isEffectivelyActive(): bool
    {
        return $this->isActive()
            && (bool) ($this->product?->is_active ?? false)
            && (bool) ($this->store?->is_active ?? false);
    }

    protected function applyEffectiveActiveConstraints(Builder $query): void
    {
        $query->whereHas('product', static fn (Builder $product): Builder => $product->where('is_active', true))
            ->whereHas('store', static fn (Builder $store): Builder => $store->where('is_active', true));
    }
}
