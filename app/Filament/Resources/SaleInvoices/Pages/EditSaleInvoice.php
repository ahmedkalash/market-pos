<?php

namespace App\Filament\Resources\SaleInvoices\Pages;

use App\Enums\SaleChannel;
use App\Exceptions\CashShiftException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\SaleInvoiceException;
use App\Filament\Concerns\HandlesBusinessLogicExceptions;
use App\Filament\Concerns\SavesAndFinalizesDocument;
use App\Filament\Resources\SaleInvoices\SaleInvoiceResource;
use App\Models\SaleInvoice;
use App\Services\SaleInvoiceService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Cancel;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Throwable;

class EditSaleInvoice extends EditRecord
{
    use HandlesBusinessLogicExceptions;
    use SavesAndFinalizesDocument;

    protected static string $resource = SaleInvoiceResource::class;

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
     * Prevent editing finalized invoices or drafts belonging to an inactive store — redirect back to view.
     */
    public function mount(int | string $record): void
    {
        parent::mount($record);

        /** @var SaleInvoice $invoice */
        $invoice = $this->record;

        if ($invoice->isFinalized() || ! ($invoice->store?->is_active ?? true)) {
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
     * @throws Cancel
     */
    protected function afterSave(): void
    {
        $this->recalculateDraftDocument();

        // Hydrate server-computed totals back into the form
        $this->refreshFormData(['subtotal', 'extra_items_total', 'total_amount']);

        $this->finalizeDocumentIfRequested();
    }

    /**
     * @throws Throwable
     * @throws SaleInvoiceException
     */
    protected function recalculateDocumentTotals(Model $document): void
    {
        /** @var SaleInvoice $document */
        SaleInvoiceService::make()->recalculateTotals($document);
    }

    /**
     * @throws Throwable
     * @throws CashShiftException
     * @throws InsufficientStockException
     * @throws SaleInvoiceException
     */
    protected function finalizeDocument(Model $document): void
    {
        /** @var SaleInvoice $document */
        SaleInvoiceService::make()->finalize($document, SaleChannel::BackOffice, (int) Auth::id());
    }

    protected function finalizeDocumentPermission(): string
    {
        return 'finalize_sale_invoice';
    }

    protected function documentTranslationFile(): string
    {
        return 'sale_invoice';
    }
}
