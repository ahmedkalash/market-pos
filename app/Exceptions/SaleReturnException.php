<?php

namespace App\Exceptions;

class SaleReturnException extends BusinessLogicException
{
    public static function refundMethodRequired(): self
    {
        return new self(
            __('sale_return.finalize_failed'),
            __('sale_return.refund_method_required')
        );
    }

    public static function originalInvoiceNotFinalized(): self
    {
        return new self(
            __('sale_return.finalize_failed'),
            __('sale_return.original_invoice_not_finalized')
        );
    }
}
