<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Concerns\HandlesBusinessLogicExceptions;
use App\Filament\Resources\Products\ProductResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;

class ListProducts extends ListRecords
{
    use HandlesBusinessLogicExceptions;

    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->modalWidth(Width::SevenExtraLarge),
        ];
    }
}
