<?php

namespace App\Filament\Resources\CashShifts\Pages;

use App\Enums\CashShiftStatus;
use App\Filament\Resources\CashShifts\CashShiftResource;
use App\Models\CashShift;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;

class ListCashShifts extends ListRecords
{
    protected static string $resource = CashShiftResource::class;

    #[On('cash-shift-updated')]
    public function refreshCashShifts(): void {}

    protected function getHeaderActions(): array
    {
        return [];
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make(__('cash_shift.tab_all')),
            'open' => Tab::make(__('cash_shift.tab_open'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', CashShiftStatus::Open))
                ->badge(fn (): ?int => CashShift::query()->open()->count() ?: null)
                ->badgeColor('success'),
            'discrepancies' => Tab::make(__('cash_shift.tab_discrepancies'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotNull('variance')->where('variance', '!=', 0))
                ->badge(fn (): ?int => CashShift::query()->whereNotNull('variance')->where('variance', '!=', 0)->count() ?: null)
                ->badgeColor('danger'),
            'balanced' => Tab::make(__('cash_shift.tab_balanced'))
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotNull('variance')->where('variance', '=', 0)),
        ];
    }
}
