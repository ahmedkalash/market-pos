<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Concerns\HandlesBusinessLogicExceptions;
use App\Filament\Resources\Products\ProductResource;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;

class EditProduct extends EditRecord
{
    use HandlesBusinessLogicExceptions;

    protected static string $resource = ProductResource::class;

    protected function isStoreClosed(): bool
    {
        return ! ($this->getRecord()->store?->is_active ?? true);
    }

    public function form(Schema $schema): Schema
    {
        return parent::form($schema)
            ->disabled(fn (): bool => $this->isStoreClosed());
    }

    protected function getFormActions(): array
    {
        if ($this->isStoreClosed()) {
            return [];
        }

        return parent::getFormActions();
    }

    protected function getHeaderActions(): array
    {
        return [
            SafeDeleteAction::make(),
        ];
    }
}
