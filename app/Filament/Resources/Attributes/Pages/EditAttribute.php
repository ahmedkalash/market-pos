<?php

namespace App\Filament\Resources\Attributes\Pages;

use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Resources\Attributes\AttributeResource;
use Filament\Resources\Pages\EditRecord;

class EditAttribute extends EditRecord
{
    protected static string $resource = AttributeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            SafeDeleteAction::make(),
        ];
    }
}
