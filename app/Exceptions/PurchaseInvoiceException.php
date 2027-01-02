<?php

namespace App\Exceptions;

class PurchaseInvoiceException extends BusinessLogicException
{
    public static function invoiceNoItemsOrExtras(): static
    {
        return new static(
            __('purchase_invoice.finalize_failed'),
            __('purchase_invoice.no_items_or_extras')
        );
    }

    public static function returnNoItemsOrExtras(): static
    {
        return new static(
            __('purchase_return.finalize_failed'),
            __('purchase_return.no_items_or_extras')
        );
    }

    public static function invoiceVariantWrongStore(int $variantId, int $storeId): static
    {
        return (new static(
            __('purchase_invoice.finalize_failed'),
            __('purchase_invoice.product_wrong_store')
        ))->withContext([
            'variant_id' => $variantId,
            'store_id' => $storeId,
        ]);
    }

    public static function returnVariantWrongStore(int $variantId, int $storeId): static
    {
        return (new static(
            __('purchase_return.finalize_failed'),
            __('purchase_return.product_wrong_store')
        ))->withContext([
            'variant_id' => $variantId,
            'store_id' => $storeId,
        ]);
    }

    public static function exceedsReturnableQuantity(float | int $max): static
    {
        return new static(
            __('purchase_return.finalize_failed'),
            __('purchase_return.exceeds_returnable_quantity', ['max' => $max])
        );
    }

    public static function variantInactive(string $item): static
    {
        return new static(
            __('purchase_invoice.finalize_failed'),
            __('purchase_invoice.variant_inactive', ['item' => $item])
        );
    }
}
