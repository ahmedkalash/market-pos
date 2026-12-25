<?php

namespace App\DTOs\Pos;

use App\Enums\PriceType;
use App\Models\ProductVariant;
use Illuminate\Contracts\Support\Arrayable;

/**
 * Canonical POS presentation DTO for a product variant.
 *
 * Shared across PosTerminal catalog cards and barcode scan responses so
 * frontend payloads stay strictly consistent without coupling unrelated
 * domain services (like BarcodeLookupService) to POS UI formatting.
 *
 * @implements Arrayable<string, mixed>
 */
final readonly class PosProductVariantDTO implements Arrayable
{
    /**
     * @param  array<int, string>  $barcodes
     */
    public function __construct(
        public int $id,
        public int $productId,
        public ?int $categoryId,
        public string $name,
        public float $price,
        public float $wholesalePrice,
        public bool $wholesaleEnabled,
        public bool $retailIsPriceNegotiable,
        public float $minRetailPrice,
        public bool $wholesaleIsPriceNegotiable,
        public float $minWholesalePrice,
        public float $wholesaleQtyThreshold,
        public string $uomName,
        public bool $allowDecimals,
        public int $allowedDecimals,
        public float $stock,
        public array $barcodes,
        public ?string $image,
        public bool $isActive,
    ) {}

    public static function fromModel(ProductVariant $variant): self
    {
        $product = $variant->product;
        $image = ($product && method_exists($product, 'getFirstMediaUrl')
            ? $product->getFirstMediaUrl('image', 'thumb')
            : null) ?: null;

        return new self(
            id: $variant->id,
            productId: $variant->product_id,
            categoryId: $product?->category_id,
            name: $variant->full_qualified_name,
            price: (float) $variant->retail_price,
            wholesalePrice: (float) $variant->wholesale_price,
            wholesaleEnabled: (bool) $variant->wholesale_enabled,
            retailIsPriceNegotiable: (bool) $variant->retail_is_price_negotiable,
            minRetailPrice: $variant->getMinimumAllowedPrice(PriceType::Retail),
            wholesaleIsPriceNegotiable: (bool) $variant->wholesale_is_price_negotiable,
            minWholesalePrice: $variant->getMinimumAllowedPrice(PriceType::Wholesale),
            wholesaleQtyThreshold: (float) $variant->wholesale_qty_threshold,
            uomName: $variant->unitOfMeasure?->name ?? '',
            allowDecimals: (bool) ($variant->unitOfMeasure?->allow_decimals ?? false),
            allowedDecimals: $variant->unitOfMeasure?->getEffectiveAllowedDecimals() ?? 0,
            stock: (float) $variant->quantity,
            barcodes: $variant->getAllBarcodesAsArray(),
            image: $image,
            isActive: $variant->isFullyActive(),
        );
    }

    /**
     * @return array{
     *     id: int,
     *     product_id: int,
     *     category_id: ?int,
     *     name: string,
     *     price: float,
     *     wholesale_price: float,
     *     wholesale_enabled: bool,
     *     retail_is_price_negotiable: bool,
     *     min_retail_price: float,
     *     wholesale_is_price_negotiable: bool,
     *     min_wholesale_price: float,
     *     wholesale_qty_threshold: float,
     *     uom_name: string,
     *     allow_decimals: bool,
     *     allowed_decimals: int,
     *     stock: float,
     *     barcodes: array<int, string>,
     *     image: ?string,
     *     is_active: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->productId,
            'category_id' => $this->categoryId,
            'name' => $this->name,
            'price' => $this->price,
            'wholesale_price' => $this->wholesalePrice,
            'wholesale_enabled' => $this->wholesaleEnabled,
            'retail_is_price_negotiable' => $this->retailIsPriceNegotiable,
            'min_retail_price' => $this->minRetailPrice,
            'wholesale_is_price_negotiable' => $this->wholesaleIsPriceNegotiable,
            'min_wholesale_price' => $this->minWholesalePrice,
            'wholesale_qty_threshold' => $this->wholesaleQtyThreshold,
            'uom_name' => $this->uomName,
            'allow_decimals' => $this->allowDecimals,
            'allowed_decimals' => $this->allowedDecimals,
            'stock' => $this->stock,
            'barcodes' => $this->barcodes,
            'image' => $this->image,
            'is_active' => $this->isActive,
        ];
    }

    /**
     * Format this variant DTO as a POS cart line-item payload for draft rehydration.
     *
     * Maps product-card keys (`id`, `price`) to cart-line keys (`variant_id`, `retail_price`)
     * and merges draft line metadata without duplicating shared variant presentation fields.
     *
     * @return array<string, mixed>
     */
    public function toCartItemArray(
        float $qty,
        string $priceType,
        string $discountType,
        float $discountAmount,
        bool $stockWarning,
    ): array {
        $fields = $this->toArray();
        unset($fields['id'], $fields['price']);

        return [
            'variant_id' => $this->id,
            'retail_price' => $this->price,
            ...$fields,
            'qty' => $qty,
            'priceType' => $priceType,
            'discountType' => $discountType,
            'discountAmount' => $discountAmount,
            'stock_warning' => $stockWarning,
        ];
    }
}
