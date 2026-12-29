<?php

namespace App\Filament\Resources\PurchaseInvoices\Pages;

use App\Enums\InvoiceType;
use App\Filament\Actions\FinalizeDocumentAction;
use App\Filament\Resources\PurchaseInvoices\PurchaseInvoiceResource;
use App\Filament\Resources\PurchaseReturns\PurchaseReturnResource;
use App\Models\PurchaseInvoice;
use App\Services\PurchaseInvoiceService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\ViewRecord;

class ViewPurchaseInvoice extends ViewRecord
{
    protected static string $resource = PurchaseInvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // ----- Draft-only actions -----
            FinalizeDocumentAction::make()
                ->label(__('purchase_invoice.finalize'))
                ->modalHeading(__('purchase_invoice.finalize_confirm_title'))
                ->modalDescription(__('purchase_invoice.finalize_confirm_body'))
                ->modalSubmitActionLabel(__('purchase_invoice.finalize'))
                ->successNotificationTitle(__('purchase_invoice.finalize_success'))
                ->failureNotificationTitle(__('purchase_invoice.finalize_failed'))
                ->authorize('finalize_purchase_invoice')
                ->using(fn (PurchaseInvoice $record) => PurchaseInvoiceService::make()->finalize($record))
                ->after(function (PurchaseInvoice $record): void {
                    $record->refresh();
                    $this->refreshFormData([
                        'status',
                        'finalized_at',
                        'total_before_tax',
                        'total_tax_amount',
                        'total_amount',
                    ]);
                }),

            Action::make('edit')
                ->label(__('filament-actions::edit.single.label'))
                ->icon('heroicon-o-pencil-square')
                ->url(fn (PurchaseInvoice $record): string => PurchaseInvoiceResource::getUrl('edit', ['record' => $record]))
                ->authorize('update_purchase_invoice')
                ->visible(fn (PurchaseInvoice $record): bool => $record->isDraft()),

            DeleteAction::make()
                ->authorize('delete_purchase_invoice')
                ->visible(fn (PurchaseInvoice $record): bool => $record->isDraft()),

            // ----- Finalized-only actions (return management) -----
            Action::make('print_thermal')
                ->label(__('app.print_receipt'))
                ->icon('heroicon-o-receipt-refund')
                ->color('gray')
                ->url(fn (PurchaseInvoice $record): string => route('invoice.print', ['type' => InvoiceType::PurchaseInvoice->value, 'id' => $record->id, 'size' => 'thermal']))
                ->openUrlInNewTab(),
            Action::make('returnItems')
                ->label(__('purchase_invoice.return_items'))
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('warning')
                ->authorize('create_purchase_return')
                ->visible(fn (PurchaseInvoice $record): bool => $record->isFinalized() && ! $record->isFullyReturned())
                ->url(fn (PurchaseInvoice $record): string => PurchaseReturnResource::getUrl('create', [
                    'original_invoice_id' => $record->id,
                ])),
        ];
    }
}
