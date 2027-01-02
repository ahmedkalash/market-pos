<?php

namespace App\Filament\Resources\Stores\Pages;

use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Actions\SafeToggleActiveAction;
use App\Filament\Resources\Stores\StoreResource;
use App\Models\Store;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

class EditStore extends EditRecord
{
    protected static string $resource = StoreResource::class;

    protected function getHeaderActions(): array
    {
        return [
            SafeToggleActiveAction::make()
                ->visible(static fn (Store $record): bool => StoreResource::canEdit($record) && (Auth::user()?->isCompanyLevel() ?? false))
                ->authorize(static fn (Store $record): bool => StoreResource::canEdit($record) && (Auth::user()?->isCompanyLevel() ?? false)),
            SafeDeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Active status transitions on EditStore go exclusively through the confirmation header action.
        unset($data['is_active']);

        return $data;
    }
}
