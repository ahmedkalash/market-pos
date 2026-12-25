<?php

namespace App\Services;

use App\Models\ProductVariant;
use App\Models\UnitOfMeasure;
use Closure;
use Illuminate\Support\Facades\Context;

class UnitOfMeasureService
{
    public static function make(): self
    {
        return new self;
    }

    /**
     * Validate a quantity against a unit's decimal precision rules.
     *
     * Uses a `1e-6` (0.000001) tolerance when comparing `$qty` to its rounded
     * value so IEEE-754 binary float noise (e.g., `0.30000000000000004`) does
     * not trigger false-positive rejections, while still catching any real
     * extra decimal digit (`>= 0.0001` for up to 3 allowed decimals).
     *
     * @return ?string Localized validation error message, or null when valid.
     */
    public function validateQuantity(UnitOfMeasure $uom, float $qty, string $productName): ?string
    {
        $maxDecimals = $uom->getEffectiveAllowedDecimals();

        if (! $uom->allow_decimals && abs($qty - round($qty)) > 1e-6) {
            return __('pos.uom_decimals_not_allowed', [
                'product' => $productName,
                'uom' => $uom->name,
            ]);
        }

        if ($uom->allow_decimals && abs($qty - round($qty, $maxDecimals)) > 1e-6) {
            return __('pos.uom_max_decimals_exceeded', [
                'product' => $productName,
                'uom' => $uom->name,
                'decimals' => $maxDecimals,
            ]);
        }

        return null;
    }

    /**
     * Return the HTML input step attribute matching a unit's decimal precision.
     */
    public function getQuantityStep(UnitOfMeasure $uom): string
    {
        if (! $uom->allow_decimals) {
            return '1';
        }

        return (string) (1 / (10 ** $uom->getEffectiveAllowedDecimals()));
    }

    /**
     * Build a Laravel validation closure enforcing UOM decimal precision for a variant.
     */
    public function quantityRuleForVariant(?int $variantId): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($variantId): void {
            if (! $variantId || ! is_numeric($value)) {
                return;
            }

            $variant = $this->resolveVariantForValidation($variantId);
            if (! $variant?->unitOfMeasure) {
                return;
            }

            if ($error = $this->validateQuantity($variant->unitOfMeasure, (float) $value, $variant->full_qualified_name)) {
                $fail($error);
            }
        };
    }

    /**
     * Resolve the HTML input step attribute for a variant's unit of measure.
     */
    public function quantityStepForVariant(?int $variantId): string
    {
        if (! $variantId) {
            return 'any';
        }

        $uom = $this->resolveVariantForValidation($variantId)?->unitOfMeasure;

        return $uom ? $this->getQuantityStep($uom) : 'any';
    }

    private function resolveVariantForValidation(int $variantId): ?ProductVariant
    {
        return Context::remember(
            "uom_validation_variant_{$variantId}",
            static fn (): ?ProductVariant => ProductVariant::with(['product', 'unitOfMeasure'])->find($variantId)
        );
    }
}
