<?php

namespace App\Exceptions;

class CashShiftException extends BusinessLogicException
{
    public static function openShiftRequired(): static
    {
        return new static(
            __('pos.checkout_failed'),
            __('cash_shift.open_shift_required')
        );
    }

    public static function backOfficeOpenShiftRequired(?string $title = null): static
    {
        return new static(
            $title ?? __('app.operation_failed'),
            __('cash_shift.back_office_open_shift_required')
        );
    }

    public static function cashSourceRequiredForOpenShift(): static
    {
        return new static(
            __('sale_return.finalize_failed'),
            __('sale_return.cash_source_required_for_open_shift')
        );
    }

    public static function shiftNotFound(?string $title = null): static
    {
        return new static(
            $title ?? __('app.operation_failed'),
            __('cash_shift.shift_not_found')
        );
    }

    public static function alreadyHasOpenShift(): static
    {
        return (new static(
            __('cash_shift.open_shift_failed'),
            __('cash_shift.already_has_open_shift')
        ))->asConflict();
    }

    public static function shiftAlreadyClosed(): static
    {
        return (new static(
            __('cash_shift.close_shift_failed'),
            __('cash_shift.shift_already_closed')
        ))->asConflict();
    }

    public static function cannotModifyClosedShift(): static
    {
        return (new static(
            __('cash_shift.record_movement_failed'),
            __('cash_shift.cannot_modify_closed_shift')
        ))->asConflict();
    }

    public static function invalidAmount(): static
    {
        return new static(
            __('app.operation_failed'),
            __('cash_shift.invalid_amount')
        );
    }

    public static function invalidReason(): static
    {
        return new static(
            __('cash_shift.record_movement_failed'),
            __('cash_shift.invalid_reason')
        );
    }
}
