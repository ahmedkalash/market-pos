<?php

namespace App\Filament\Resources\UnitOfMeasures\Pages;

use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Resources\UnitOfMeasures\UnitOfMeasureResource;
use Filament\Resources\Pages\EditRecord;

class EditUnitOfMeasure extends EditRecord
{
    protected static string $resource = UnitOfMeasureResource::class;

    protected function getHeaderActions(): array
    {
        return [
            SafeDeleteAction::make(),
        ];
    }
}
