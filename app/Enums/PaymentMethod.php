<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum PaymentMethod: string implements HasColor, HasLabel
{
    case Cash = 'cash';
    case Card = 'card';
    case MobileWallet = 'mobile_wallet';
    case Instapay = 'instapay';

    public function getLabel(): string
    {
        return match ($this) {
            self::Cash => __('sale_invoice.payment_method_cash'),
            self::Card => __('sale_invoice.payment_method_card'),
            self::MobileWallet => __('sale_invoice.payment_method_mobile_wallet'),
            self::Instapay => __('sale_invoice.payment_method_instapay'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Cash => 'success',
            self::Card => 'info',
            self::MobileWallet => 'warning',
            self::Instapay => 'primary',
        };
    }
}
