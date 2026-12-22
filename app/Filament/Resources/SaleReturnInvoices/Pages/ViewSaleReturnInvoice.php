<?php

namespace App\Filament\Resources\SaleReturnInvoices\Pages;

use App\Enums\InvoiceType;
use App\Filament\Resources\SaleReturnInvoices\SaleReturnInvoiceResource;
use App\Filament\Resources\SaleReturnInvoices\Schemas\SaleReturnInvoiceForm;
use App\Models\SaleReturnInvoice;
use App\Services\SaleInvoiceService;
use App\Support\FinalizeActionRunner;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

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
            Action::make('finalize')
                ->label(__('app.finalize'))
                ->modalHeading(__('sale_return.finalize_confirm_title'))
                ->modalDescription(fn (SaleReturnInvoice $record): string|HtmlString => SaleReturnInvoiceForm::finalizeModalDescription(
                    baseDescription: __('sale_return.finalize_confirm_body'),
                    storeId: $record->store_id,
                    refundMethod: $record->refund_method,
                    refundCashSource: $record->refund_cash_source,
                ))
                ->successNotificationTitle(__('sale_return.finalize_success'))
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->requiresConfirmation()
                ->authorize('finalize_sale_return')
                ->visible(fn (SaleReturnInvoice $record): bool => ! $record->isFinalized())
                ->action(function (SaleReturnInvoice $record): void {
                    FinalizeActionRunner::run(
                        callback: fn () => SaleInvoiceService::make()->finalizeReturn($record, userId: (int) Auth::id()),
                        record: $record,
                        logContextPrefix: 'Sale Return View',
                        failureNotificationTitle: __('sale_return.finalize_failed'),
                    );

                    $record->refresh();
                    $record->load(['cashShift.user']);
                    $this->refreshFormData([
                        'status',
                        'finalized_at',
                        'total_refund_amount',
                        'cash_shift_id',
                        'refund_cash_source',
                    ]);
                }),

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
