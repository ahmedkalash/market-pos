<?php

namespace App\Exceptions;

use App\Models\ProductVariant;

/**
 * Thrown when an inventory operation attempts to withdraw more stock
 * than is currently available for a given variant.
 */
class InsufficientStockException extends BusinessLogicException
{
    public function __construct(
        public readonly ProductVariant $variant,
        public readonly float $requested,
        public readonly float $available,
    ) {
        parent::__construct(
            title: __('pos.insufficient_stock'),
            message: __('app.insufficient_stock_exception_message', [
                'product' => $variant->product?->name ?? $variant->id,
                'requested' => $requested,
                'available' => $available,
            ]),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return [
            'variant_id' => $this->variant->id,
            'requested' => $this->requested,
            'available' => $this->available,
        ];
    }
}
