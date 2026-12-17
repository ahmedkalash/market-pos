<?php

namespace App\Exceptions;

class CashShiftException extends BusinessLogicException
{
    public static function openShiftRequired(): self
    {
        return new self(
            __('pos.checkout_failed'),
            __('cash_shift.open_shift_required')
        );
    }

    public static function alreadyHasOpenShift(): self
    {
        return new self(
            __('cash_shift.open_shift_failed'),
            __('cash_shift.already_has_open_shift')
        );
    }

    public static function shiftAlreadyClosed(): self
    {
        return new self(
            __('cash_shift.close_shift_failed'),
            __('cash_shift.shift_already_closed')
        );
    }

    public static function cannotModifyClosedShift(): self
    {
        return new self(
            __('cash_shift.record_movement_failed'),
            __('cash_shift.cannot_modify_closed_shift')
        );
    }

    public static function invalidAmount(): self
    {
        return new self(
            __('app.operation_failed'),
            __('cash_shift.invalid_amount')
        );
    }

    public static function storeMismatch(): self
    {
        return new self(
            __('app.operation_failed'),
            __('cash_shift.shift_store_mismatch')
        );
    }
}
