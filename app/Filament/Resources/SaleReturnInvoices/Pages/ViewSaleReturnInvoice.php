<?php

namespace App\Filament\Resources\SaleReturnInvoices\Pages;

use App\Enums\InvoiceType;
use App\Filament\Resources\SaleReturnInvoices\SaleReturnInvoiceResource;
use App\Filament\Resources\SaleReturnInvoices\Tables\SaleReturnInvoicesTable;
use App\Models\SaleReturnInvoice;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewSaleReturnInvoice extends ViewRecord
{
    protected static string $resource = SaleReturnInvoiceResource::class;

    protected function resolveRecord(int|string $key): SaleReturnInvoice
    {
        /** @var SaleReturnInvoice $record */
        $record = parent::resolveRecord($key);

        return $record->load(['cashShift.user']);
    }

    protected function getHeaderActions(): array
    {
        return [
            SaleReturnInvoicesTable::makeFinalizeAction(
                logContextPrefix: 'Sale Return View',
                label: __('app.finalize'),
                modalHeading: __('sale_return.finalize_confirm_title'),
                modalDescription: __('sale_return.finalize_confirm_body'),
                icon: 'heroicon-o-check-badge',
                successNotificationTitle: __('sale_return.finalize_success'),
                afterFinalize: function (SaleReturnInvoice $record): void {
                    $record->refresh();
                    $record->load(['cashShift.user']);
                    $this->refreshFormData([
                        'status',
                        'finalized_at',
                        'total_refund_amount',
                        'cash_shift_id',
                        'refund_cash_source',
                    ]);
                },
            ),

            Action::make('print_thermal')
                ->label(__('app.print_receipt'))
                ->icon('heroicon-o-receipt-refund')
                ->color('gray')
                ->url(fn (SaleReturnInvoice $record): string => route('invoice.print', ['type' => InvoiceType::SaleReturn->value, 'id' => $record->id, 'size' => 'thermal']))
                ->openUrlInNewTab(),

            EditAction::make()
                ->authorize('update_sale_return')
                ->visible(fn (SaleReturnInvoice $record): bool => ! $record->isFinalized()),

            DeleteAction::make()
                ->authorize('delete_sale_return')
                ->visible(fn (SaleReturnInvoice $record): bool => ! $record->isFinalized()),
        ];
    }
}
