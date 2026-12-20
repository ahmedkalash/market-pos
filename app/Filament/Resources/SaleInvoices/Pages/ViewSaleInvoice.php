<?php

namespace App\Filament\Resources\SaleInvoices\Pages;

use App\Enums\InvoiceType;
use App\Enums\SaleChannel;
use App\Exceptions\BusinessLogicException;
use App\Exceptions\InsufficientStockException;
use App\Filament\Resources\SaleInvoices\SaleInvoiceResource;
use App\Filament\Resources\SaleReturnInvoices\SaleReturnInvoiceResource;
use App\Models\SaleInvoice;
use App\Services\SaleInvoiceService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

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
                    try {
                        SaleInvoiceService::make()->finalize($record, SaleChannel::BackOffice, (int) Auth::id());
                    } catch (BusinessLogicException|InsufficientStockException|RuntimeException $e) {
                        Log::warning('Sale Invoice View Finalize Rejected', [
                            'company_id' => $record->company_id,
                            'store_id' => $record->store_id,
                            'invoice_id' => $record->id,
                            'user_id' => Auth::id(),
                            'exception' => $e::class,
                            'message' => $e->getMessage(),
                        ]);

                        Notification::make()
                            ->title(__('sale_invoice.finalize_failed'))
                            ->body($e->getMessage())
                            ->danger()
                            ->send();

                        $this->halt(true);
                    } catch (Throwable $e) {
                        Log::error('Sale Invoice View Finalize Failed', [
                            'company_id' => $record->company_id,
                            'store_id' => $record->store_id,
                            'invoice_id' => $record->id,
                            'user_id' => Auth::id(),
                            'exception' => $e::class,
                            'error' => $e->getMessage(),
                            'trace' => $e->getTraceAsString(),
                        ]);

                        report($e);

                        Notification::make()
                            ->title(__('sale_invoice.finalize_failed'))
                            ->body(__('pos.unexpected_error'))
                            ->danger()
                            ->send();

                        $this->halt(true);
                    }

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
