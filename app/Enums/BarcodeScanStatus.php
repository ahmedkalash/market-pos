<?php

namespace App\Enums;

enum BarcodeScanStatus: string
{
    case Found = 'found';
    case NotFound = 'not_found';
    case Inactive = 'inactive';
    case OutOfStock = 'out_of_stock';

    /**
     * Get all backed string values for barcode scan statuses.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
