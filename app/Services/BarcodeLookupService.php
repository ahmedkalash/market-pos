<?php

namespace App\Services;

use App\DTOs\BarcodeLookupResultDTO;
use App\Enums\BarcodeScanStatus;
use App\Models\ProductBarcode;

/**
 * Stateless, Octane-safe barcode normalization and lookup service.
 *
 * Strictly responsible for normalizing raw barcode input and resolving exact
 * matches against the unique `product_barcodes.barcode` index. Callers own
 * presentation formatting (e.g. PosProductVariantDTO for the POS Terminal).
 */
class BarcodeLookupService
{
    /** @var array<string, string> */
    private const array ARABIC_DIGIT_MAP = [
        '٠' => '0',
        '١' => '1',
        '٢' => '2',
        '٣' => '3',
        '٤' => '4',
        '٥' => '5',
        '٦' => '6',
        '٧' => '7',
        '٨' => '8',
        '٩' => '9',
        '۰' => '0',
        '۱' => '1',
        '۲' => '2',
        '۳' => '3',
        '۴' => '4',
        '۵' => '5',
        '۶' => '6',
        '۷' => '7',
        '۸' => '8',
        '۹' => '9',
    ];

    public static function make(): self
    {
        return app(static::class);
    }

    /**
     * Normalize a raw barcode string by removing control characters,
     * converting Arabic-Indic/Persian numerals to ASCII digits, and trimming whitespace.
     */
    public function normalize(string $rawBarcode): string
    {
        $withoutControlChars = preg_replace('/[\x00-\x1F\x7F]+/', '', $rawBarcode) ?? '';
        $asciiDigits = strtr($withoutControlChars, self::ARABIC_DIGIT_MAP);

        return trim($asciiDigits);
    }

    /**
     * Look up an exact barcode against the unique B-Tree index for the given store.
     *
     * Relies on active BelongsToCompany/BelongsToStore global scopes for tenant
     * isolation, layers filterByStore() for explicit store scoping (company-level admins,
     * CLI, and unauthenticated unit tests), and enforces dual active checks and live stock verification.
     */
    public function lookup(string $rawBarcode, int $storeId): BarcodeLookupResultDTO
    {
        $normalized = $this->normalize($rawBarcode);

        if ($normalized === '') {
            return new BarcodeLookupResultDTO(
                status: BarcodeScanStatus::NotFound,
                barcode: '',
            );
        }

        $barcodeRecord = ProductBarcode::query()
            ->where('barcode', $normalized)
            ->whereHas('productVariant', static function ($query) use ($storeId): void {
                $query->filterByStore($storeId);
            })
            ->with([
                'productVariant' => static function ($query) use ($storeId): void {
                    $query->filterByStore($storeId)
                        ->with(['product', 'unitOfMeasure', 'barcodes']);
                },
            ])
            ->first();

        $variant = $barcodeRecord?->productVariant;

        if (! $variant) {
            return new BarcodeLookupResultDTO(
                status: BarcodeScanStatus::NotFound,
                barcode: $normalized,
            );
        }

        if (! $variant->isFullyActive()) {
            return new BarcodeLookupResultDTO(
                status: BarcodeScanStatus::Inactive,
                barcode: $normalized,
                variant: $variant,
            );
        }

        if ((float) $variant->quantity <= 0) {
            return new BarcodeLookupResultDTO(
                status: BarcodeScanStatus::OutOfStock,
                barcode: $normalized,
                variant: $variant,
            );
        }

        return new BarcodeLookupResultDTO(
            status: BarcodeScanStatus::Found,
            barcode: $normalized,
            variant: $variant,
        );
    }
}
