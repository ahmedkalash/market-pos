<?php

namespace App\Filament\Resources\SaleReturnInvoices\Pages;

use App\Enums\InvoiceType;
use App\Filament\Actions\FinalizeDocumentAction;
use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Helpers\ReturnInactiveItemHelper;
use App\Filament\Resources\SaleReturnInvoices\SaleReturnInvoiceResource;
use App\Filament\Resources\SaleReturnInvoices\Schemas\SaleReturnInvoiceForm;
use App\Models\SaleReturnInvoice;
use App\Services\SaleInvoiceService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

class ViewSaleReturnInvoice extends ViewRecord
{
    protected static string $resource = SaleReturnInvoiceResource::class;

    protected function resolveRecord(int | string $key): SaleReturnInvoice
    {
        /** @var SaleReturnInvoice $record */
        $record = parent::resolveRecord($key);

        return $record->load(['store', 'cashShift.user', 'items.variant.product']);
    }

    protected function getHeaderActions(): array
    {
        return [
            FinalizeDocumentAction::make()
                ->label(__('app.finalize'))
                ->modalHeading(__('sale_return.finalize_confirm_title'))
                ->modalDescription(fn (SaleReturnInvoice $record): string | HtmlString => SaleReturnInvoiceForm::finalizeModalDescription(
                    baseDescription: __('sale_return.finalize_confirm_body'),
                    storeId: $record->store_id,
                    refundMethod: $record->refund_method,
                    refundCashSource: $record->refund_cash_source,
                    inactiveItemNames: ReturnInactiveItemHelper::inactiveItemNamesForDocument($record),
                ))
                ->successNotificationTitle(__('sale_return.finalize_success'))
                ->failureNotificationTitle(__('sale_return.finalize_failed'))
                ->authorize('finalize_sale_return')
                ->using(fn (SaleReturnInvoice $record) => SaleInvoiceService::make()->finalizeReturn($record, userId: (int) Auth::id()))
                ->after(function (SaleReturnInvoice $record): void {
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
                ->visible(fn (SaleReturnInvoice $record): bool => ! $record->isFinalized() && ($record->store?->is_active ?? true)),

            SafeDeleteAction::make()
                ->authorize('delete_sale_return')
                ->visible(fn (SaleReturnInvoice $record): bool => ! $record->isFinalized()),
        ];
    }
}
