<?php

namespace App\DTOs;

use App\Enums\BarcodeScanStatus;
use App\Models\ProductVariant;

/**
 * Typed result returned by BarcodeLookupService::lookup().
 */
final readonly class BarcodeLookupResultDTO
{
    public function __construct(
        public BarcodeScanStatus $status,
        public string $barcode,
        public ?ProductVariant $variant = null,
    ) {}

    public function isFound(): bool
    {
        return $this->status === BarcodeScanStatus::Found && $this->variant !== null;
    }

    public function productName(): ?string
    {
        return $this->variant?->full_qualified_name;
    }

    public function stock(): ?float
    {
        return $this->variant !== null ? (float) $this->variant->quantity : null;
    }
}
