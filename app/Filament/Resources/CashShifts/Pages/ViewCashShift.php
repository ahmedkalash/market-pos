<?php

namespace App\Filament\Resources\CashShifts\Pages;

use App\Filament\Resources\CashShifts\CashShiftResource;
use App\Filament\Resources\CashShifts\Tables\CashShiftsTable;
use App\Models\CashShift;
use Filament\Resources\Pages\ViewRecord;

class ViewCashShift extends ViewRecord
{
    protected static string $resource = CashShiftResource::class;

    protected function resolveRecord(int|string $key): CashShift
    {
        /** @var CashShift $record */
        $record = parent::resolveRecord($key);

        return $record->load(['store', 'user', 'closedBy', 'movements.user']);
    }

    protected function getHeaderActions(): array
    {
        return [
            CashShiftsTable::makeForceCloseAction(function (CashShift $record): void {
                $record->refresh();
                $record->load(['store', 'user', 'closedBy', 'movements.user']);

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
