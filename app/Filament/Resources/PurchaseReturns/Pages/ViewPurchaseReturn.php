<?php

namespace App\Filament\Resources\PurchaseReturns\Pages;

use App\Enums\InvoiceType;
use App\Filament\Actions\FinalizeDocumentAction;
use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Helpers\ReturnInactiveItemHelper;
use App\Filament\Resources\PurchaseReturns\PurchaseReturnResource;
use App\Filament\Resources\PurchaseReturns\Schemas\PurchaseReturnForm;
use App\Models\PurchaseReturn;
use App\Services\PurchaseInvoiceService;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\HtmlString;

class ViewPurchaseReturn extends ViewRecord
{
    protected static string $resource = PurchaseReturnResource::class;

    protected function resolveRecord(int | string $key): PurchaseReturn
    {
        /** @var PurchaseReturn $record */
        $record = parent::resolveRecord($key);

        return $record->load(['store', 'items.variant.product']);
    }

    protected function getHeaderActions(): array
    {
        return [
            FinalizeDocumentAction::make()
                ->label(__('purchase_return.finalize'))
                ->modalHeading(__('purchase_return.finalize_confirm_title'))
                ->modalDescription(fn (PurchaseReturn $record): string | HtmlString => PurchaseReturnForm::finalizeModalDescription(
                    baseDescription: __('purchase_return.finalize_confirm_body'),
                    inactiveItemNames: ReturnInactiveItemHelper::inactiveItemNamesForDocument($record),
                ))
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
                ->visible(fn (PurchaseReturn $record): bool => ! $record->isFinalized() && ($record->store?->is_active ?? true)),

            SafeDeleteAction::make()
                ->authorize('delete_purchase_return')
                ->visible(fn (PurchaseReturn $record): bool => ! $record->isFinalized()),
        ];
    }
}
