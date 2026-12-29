<?php

namespace App\Filament\Resources\CashShifts\Pages;

use App\Filament\Resources\CashShifts\CashShiftResource;
use App\Filament\Resources\CashShifts\Tables\CashShiftsTable;
use App\Models\CashShift;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Attributes\On;

class ViewCashShift extends ViewRecord
{
    protected static string $resource = CashShiftResource::class;

    #[On('cash-shift-updated')]
    public function refreshCashShiftState(): void
    {
        /** @var CashShift $record */
        $record = $this->record;
        $record->refresh();
        $record->clearBreakdownCache();
        $record->load(['store', 'user', 'closedBy']);

        $this->refreshFormData([
            'status',
            'closed_by',
            'closed_at',
            'expected_cash',
            'actual_cash',
            'variance',
            'notes',
        ]);
    }

    protected function resolveRecord(int | string $key): CashShift
    {
        /** @var CashShift $record */
        $record = parent::resolveRecord($key);

        return $record->load(['store', 'user', 'closedBy']);
    }

    protected function getHeaderActions(): array
    {
        return [
            CashShiftsTable::makeForceCloseAction(function (CashShift $record): void {
                $record->refresh();
                $record->clearBreakdownCache();
                $record->load(['store', 'user', 'closedBy']);

                $this->refreshFormData([
                    'status',
                    'closed_by',
                    'closed_at',
                    'expected_cash',
                    'actual_cash',
                    'variance',
                    'notes',
                ]);
            }),
        ];
    }
}
