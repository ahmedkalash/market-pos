<?php

namespace App\Filament\Resources\SaleInvoices\Pages;

use App\Enums\InvoiceType;
use App\Enums\SaleChannel;
use App\Filament\Resources\SaleInvoices\SaleInvoiceResource;
use App\Filament\Resources\SaleReturnInvoices\SaleReturnInvoiceResource;
use App\Models\SaleInvoice;
use App\Services\SaleInvoiceService;
use App\Support\FinalizeActionRunner;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;

class ViewSaleInvoice extends ViewRecord
{
    protected static string $resource = SaleInvoiceResource::class;

    protected function resolveRecord(int|string $key): SaleInvoice
    {
        /** @var SaleInvoice $record */
        $record = parent::resolveRecord($key);

        return $record->load(['cashShift.user']);
    }

    protected function getHeaderActions(): array
    {
        return [
            // ----- Draft-only actions -----
            Action::make('finalize')
                ->label(__('sale_invoice.finalize'))
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading(__('sale_invoice.finalize_confirm_title'))
                ->modalDescription(__('sale_invoice.finalize_confirm_body'))
                ->modalSubmitActionLabel(__('sale_invoice.finalize'))
                ->successNotificationTitle(__('sale_invoice.finalized_success'))
                ->authorize('finalize_sale_invoice')
                ->visible(fn (SaleInvoice $record): bool => $record->isDraft())
                ->action(function (SaleInvoice $record): void {
                    FinalizeActionRunner::run(
                        callback: fn () => SaleInvoiceService::make()->finalize($record, SaleChannel::BackOffice, (int) Auth::id()),
                        record: $record,
                        logContextPrefix: 'Sale Invoice View',
                        failureNotificationTitle: __('sale_invoice.finalize_failed'),
                    );

                    $record->refresh();
                    $record->load(['cashShift.user']);
                    $this->refreshFormData([
                        'status',
                        'payment_method',
                        'finalized_at',
                        'cash_shift_id',
                        'total_before_tax',
                        'total_tax_amount',
                        'total_amount',
                    ]);
                }),

            Action::make('edit')
                ->label(__('filament-actions::edit.single.label'))
                ->icon('heroicon-o-pencil-square')
                ->url(fn (SaleInvoice $record): string => SaleInvoiceResource::getUrl('edit', ['record' => $record]))
                ->authorize('update_sale_invoice')
                ->visible(fn (SaleInvoice $record): bool => $record->isDraft()),

            DeleteAction::make()
                ->authorize('delete_sale_invoice')
                ->visible(fn (SaleInvoice $record): bool => $record->isDraft()),

            Action::make('print_thermal')
                ->label(__('app.print_receipt'))
                ->icon('heroicon-o-receipt-refund')
                ->color('gray')
                ->url(fn (SaleInvoice $record): string => route('invoice.print', ['type' => InvoiceType::SaleInvoice->value, 'id' => $record->id, 'size' => 'thermal']))
                ->openUrlInNewTab(),

            Action::make('create_return')
                ->label(__('app.create_return'))
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('warning')
                ->url(fn (SaleInvoice $record): string => SaleReturnInvoiceResource::getUrl('create', ['original_invoice_id' => $record->id]))
                ->visible(fn (SaleInvoice $record): bool => $record->isFinalized()),
        ];
    }
}
