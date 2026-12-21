<?php

namespace App\Filament\Resources\SaleInvoices\Pages;

use App\Enums\SaleChannel;
use App\Exceptions\BusinessLogicException;
use App\Exceptions\InsufficientStockException;
use App\Filament\Concerns\ValidatesBeforeFinalizeConfirmation;
use App\Filament\Resources\SaleInvoices\SaleInvoiceResource;
use App\Models\SaleInvoice;
use App\Services\SaleInvoiceService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use RuntimeException;
use Throwable;

class EditSaleInvoice extends EditRecord
{
    use ValidatesBeforeFinalizeConfirmation;

    protected static string $resource = SaleInvoiceResource::class;

    #[Locked]
    public bool $shouldFinalize = false;

    protected function getFormActions(): array
    {
        return [
            Action::make('finalize')
                ->label(__('sale_invoice.finalize'))
                ->modalHeading(__('sale_invoice.finalize_confirm_title') ?? __('sale_invoice.finalize'))
                ->modalDescription(__('sale_invoice.finalize_confirmation'))
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->requiresConfirmation()
                ->authorize('finalize_sale_invoice')
                ->mountUsing(function (): void {
                    $this->validateFormBeforeFinalizeConfirmation();
                })
                ->action(function (): void {
                    $this->runWithFinalize(fn () => $this->save());
                }),
            $this->getSaveFormAction()
                ->label(__('sale_invoice.save_as_draft'))
                ->authorize('update_sale_invoice'),
            $this->getCancelFormAction(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }

    /**
     * Prevent editing finalized invoices — redirect back to view.
     */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        /** @var SaleInvoice $invoice */
        $invoice = $this->record;

        if ($invoice->isFinalized()) {
            $this->redirect($this->getResource()::getUrl('view', ['record' => $invoice]));
        }
    }

    /**
     * @throws Halt
     */
    protected function afterValidate(): void
    {
        // Filter out repeater rows with 0 quantity
        if (isset($this->data['items']) && is_array($this->data['items'])) {
            $this->data['items'] = array_filter(
                $this->data['items'],
                fn ($item) => (float) ($item['quantity'] ?? 0) > 0
            );
        }

        $hasItems = ! empty($this->data['items']);
        $hasExtraItems = ! empty($this->data['extraItems']);

        // Allow extra-items-only invoices (e.g. fee invoice)
        if (! $hasItems && ! $hasExtraItems) {
            Notification::make()
                ->title(__('sale_invoice.no_items_or_extras'))
                ->danger()
                ->send();

            $this->halt();
        }
    }

    /**
     * @throws Halt
     */
    protected function afterSave(): void
    {
        /** @var SaleInvoice $invoice */
        $invoice = $this->record;

        try {
            SaleInvoiceService::make()->recalculateTotals($invoice);
        } catch (Throwable $e) {
            Notification::make()
                ->title(__('sale_invoice.recalculate_failed'))
                ->body($e->getMessage())
                ->danger()
                ->send();

            $this->halt(true);
        }

        // Hydrate server-computed totals back into the form
        $this->refreshFormData(['subtotal', 'extra_items_total', 'total_amount', 'total_before_tax', 'total_tax_amount']);

        if ($this->shouldFinalize) {
            $this->shouldFinalize = false;

            $this->authorize('finalize_sale_invoice');
            try {
                SaleInvoiceService::make()->finalize($invoice, SaleChannel::BackOffice, (int) Auth::id());

                Notification::make()
                    ->success()
                    ->title(__('sale_invoice.finalized_success'))
                    ->send();
            } catch (BusinessLogicException|InsufficientStockException|RuntimeException $e) {
                Log::warning('Sale Invoice Edit & Finalize Rejected', [
                    'company_id' => $invoice->company_id,
                    'store_id' => $invoice->store_id,
                    'invoice_id' => $invoice->id,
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
                Log::error('Sale Invoice Edit & Finalize Failed', [
                    'company_id' => $invoice->company_id,
                    'store_id' => $invoice->store_id,
                    'invoice_id' => $invoice->id,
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
        }
    }
}
