<?php

namespace App\Filament\Resources\Vendors\Pages;

use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Resources\Vendors\VendorResource;
use Filament\Resources\Pages\EditRecord;

class EditVendor extends EditRecord
{
    protected static string $resource = VendorResource::class;

    protected function getHeaderActions(): array
    {
        return [
            SafeDeleteAction::make(),
        ];
    }
}
