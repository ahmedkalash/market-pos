<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum CashSource: string implements HasColor, HasLabel
{
    case Drawer = 'drawer';
    case StoreSafe = 'store_safe';

    public function getLabel(): string
    {
        return match ($this) {
            self::Drawer => __('sale_return.cash_source_drawer'),
            self::StoreSafe => __('sale_return.cash_source_store_safe'),
        };
    }

    public function getColor(): string | array | null
    {
        return match ($this) {
            self::Drawer => 'warning',
            self::StoreSafe => 'info',
        };
    }
}
