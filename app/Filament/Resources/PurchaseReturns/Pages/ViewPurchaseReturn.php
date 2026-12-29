<?php

namespace App\Filament\Resources\PurchaseReturns\Pages;

use App\Enums\InvoiceType;
use App\Filament\Actions\FinalizeDocumentAction;
use App\Filament\Resources\PurchaseReturns\PurchaseReturnResource;
use App\Models\PurchaseReturn;
use App\Services\PurchaseInvoiceService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\ViewRecord;

class ViewPurchaseReturn extends ViewRecord
{
    protected static string $resource = PurchaseReturnResource::class;

    protected function getHeaderActions(): array
    {
        return [
            FinalizeDocumentAction::make()
                ->label(__('purchase_return.finalize'))
                ->modalHeading(__('purchase_return.finalize_confirm_title'))
                ->modalDescription(__('purchase_return.finalize_confirm_body'))
                ->modalSubmitActionLabel(__('purchase_return.finalize'))
                ->successNotificationTitle(__('purchase_return.finalize_success'))
                ->failureNotificationTitle(__('purchase_return.finalize_failed'))
                ->authorize('finalize_purchase_return')
                ->using(fn (PurchaseReturn $record) => PurchaseInvoiceService::make()->finalizeReturn($record))
                ->after(function (PurchaseReturn $record): void {
                    $record->refresh();
                    $this->refreshFormData([
                        'status',
                        'finalized_at',
                        'total_before_tax',
                        'total_tax_amount',
                        'total_amount',
                    ]);
                }),

            Action::make('print_thermal')
                ->label(__('app.print_receipt'))
                ->icon('heroicon-o-receipt-refund')
                ->color('gray')
                ->url(fn (PurchaseReturn $record): string => route('invoice.print', ['type' => InvoiceType::PurchaseReturn->value, 'id' => $record->id, 'size' => 'thermal']))
                ->openUrlInNewTab(),

            Action::make('edit')
                ->label(__('filament-actions::edit.single.label'))
                ->icon('heroicon-o-pencil-square')
                ->url(fn (PurchaseReturn $record): string => PurchaseReturnResource::getUrl('edit', ['record' => $record]))
                ->authorize('update_purchase_return')
                ->visible(fn (PurchaseReturn $record): bool => ! $record->isFinalized()),

            DeleteAction::make()
                ->authorize('delete_purchase_return')
                ->visible(fn (PurchaseReturn $record): bool => ! $record->isFinalized()),
        ];
    }
}
