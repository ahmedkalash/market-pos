<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum CashMovementType: string implements HasColor, HasLabel
{
    case CashIn = 'cash_in';
    case CashDrop = 'cash_drop';
    case PettyCashOut = 'petty_cash_out';
    case CashRefund = 'cash_refund';

    public function getLabel(): string
    {
        return match ($this) {
            self::CashIn => __('cash_shift.type_cash_in'),
            self::CashDrop => __('cash_shift.type_cash_drop'),
            self::PettyCashOut => __('cash_shift.type_petty_cash_out'),
            self::CashRefund => __('cash_shift.type_cash_refund'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::CashIn => 'success',
            self::CashDrop => 'warning',
            self::PettyCashOut => 'danger',
            self::CashRefund => 'danger',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::CashIn => __('cash_shift.type_cash_in_desc'),
            self::CashDrop => __('cash_shift.type_cash_drop_desc'),
            self::PettyCashOut => __('cash_shift.type_petty_cash_out_desc'),
            self::CashRefund => __('cash_shift.type_cash_refund_desc'),
        };
    }

    public function direction(): int
    {
        return match ($this) {
            self::CashIn => 1,
            self::CashDrop, self::PettyCashOut, self::CashRefund => -1,
        };
    }

    /**
     * Determine whether this movement adds cash into the shift drawer.
     *
     * Returns `true` for inflows (`CashIn`, which increase expected drawer cash)
     * and `false` for outflows (`CashDrop`, `PettyCashOut`, `CashRefund`, which reduce it).
     */
    public function isInflow(): bool
    {
        return $this->direction() > 0;
    }
}
