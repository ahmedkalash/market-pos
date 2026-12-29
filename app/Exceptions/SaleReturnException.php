<?php

namespace App\Exceptions;

class SaleReturnException extends BusinessLogicException
{
    public static function refundMethodRequired(): static
    {
        return new static(
            __('sale_return.finalize_failed'),
            __('sale_return.refund_method_required')
        );
    }

    public static function originalInvoiceNotFinalized(): static
    {
        return new static(
            __('sale_return.finalize_failed'),
            __('sale_return.original_invoice_not_finalized')
        );
    }

    public static function noItemsOrExtras(): static
    {
        return new static(
            __('sale_return.finalize_failed'),
            __('sale_return.no_items_or_extras')
        );
    }

    public static function variantWrongStore(int $variantId, int $storeId): static
    {
        return (new static(
            __('sale_return.finalize_failed'),
            __('sale_return.product_wrong_store')
        ))->withContext([
            'variant_id' => $variantId,
            'store_id' => $storeId,
        ]);
    }

    public static function missingOriginalItem(string $itemName): static
    {
        return new static(
            __('sale_return.finalize_failed'),
            __('sale_return.missing_original_item', ['item_name' => $itemName])
        );
    }

    public static function exceedsReturnableQuantity(float | int $max, string $itemName): static
    {
        return new static(
            __('sale_return.finalize_failed'),
            __('sale_return.exceeds_returnable_quantity_for_item', [
                'max' => $max,
                'item_name' => $itemName,
            ])
        );
    }
}
