<?php

namespace App\Exceptions;

class SaleInvoiceException extends BusinessLogicException
{
    public static function noItemsOrExtras(): static
    {
        return new static(
            __('sale_invoice.finalize_failed'),
            __('sale_invoice.no_items_or_extras')
        );
    }

    public static function invoiceDiscountBreachesMinimumTotal(): static
    {
        return new static(
            __('sale_invoice.recalculate_failed'),
            __('sale_invoice.invoice_discount_breaches_minimum_total')
        );
    }

    public static function wholesaleNotEnabled(string $item): static
    {
        return new static(
            __('sale_invoice.finalize_failed'),
            __('sale_invoice.wholesale_not_enabled', ['item' => $item])
        );
    }

    public static function wholesaleMinQtyBreached(string $item, float | int $min): static
    {
        return new static(
            __('sale_invoice.recalculate_failed'),
            __('sale_invoice.wholesale_min_qty_breached', [
                'item' => $item,
                'min' => $min,
            ])
        );
    }

    public static function itemNotNegotiable(string $item): static
    {
        return new static(
            __('sale_invoice.recalculate_failed'),
            __('sale_invoice.item_not_negotiable', ['item' => $item])
        );
    }

    public static function itemBelowMinimum(string $item, float | int $min): static
    {
        return new static(
            __('sale_invoice.recalculate_failed'),
            __('sale_invoice.item_below_minimum', [
                'item' => $item,
                'min' => $min,
            ])
        );
    }

    public static function variantWrongStore(int $variantId, int $storeId): static
    {
        return (new static(
            __('sale_invoice.finalize_failed'),
            __('sale_invoice.product_wrong_store')
        ))->withContext([
            'variant_id' => $variantId,
            'store_id' => $storeId,
        ]);
    }

    public static function variantInactive(string $item): static
    {
        return new static(
            __('sale_invoice.finalize_failed'),
            __('sale_invoice.variant_inactive', ['item' => $item])
        );
    }
}
