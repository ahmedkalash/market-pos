<?php

namespace App\Filament\Resources\Vendors\Pages;

use App\Filament\Resources\Vendors\VendorResource;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Auth;

class ListVendors extends ListRecords
{
    protected static string $resource = VendorResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->modalWidth(Width::FiveExtraLarge)
                ->mutateDataUsing(static function (array $data): array {
                    /** @var User|null $user */
                    $user = Auth::user();
                    if ($user?->isStoreLevel()) {
                        $data['is_active'] = true;
                    }

                    return $data;
                }),
        ];
    }
}
