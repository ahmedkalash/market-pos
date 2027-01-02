<?php

namespace App\Filament\Resources\PurchaseInvoices\Pages;

use App\Enums\SequenceType;
use App\Exceptions\PurchaseInvoiceException;
use App\Filament\Concerns\HandlesBusinessLogicExceptions;
use App\Filament\Concerns\SavesAndFinalizesDocument;
use App\Filament\Resources\PurchaseInvoices\PurchaseInvoiceResource;
use App\Models\PurchaseInvoice;
use App\Services\PurchaseInvoiceService;
use App\Services\SequenceService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Cancel;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Throwable;

class CreatePurchaseInvoice extends CreateRecord
{
    use HandlesBusinessLogicExceptions;
    use SavesAndFinalizesDocument;

    protected static string $resource = PurchaseInvoiceResource::class;

    protected function getFormActions(): array
    {
        return [
            Action::make('createAndFinalize')
                ->label(__('purchase_invoice.create_and_finalize'))
                ->requiresConfirmation()
                ->modalHeading(__('purchase_invoice.finalize_confirm_title') ?? __('purchase_invoice.finalize'))
                ->modalDescription(__('purchase_invoice.finalize_confirmation'))
                ->authorize('finalize_purchase_invoice')
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->mountUsing(function (): void {
                    $this->validateFormBeforeFinalizeConfirmation();
                })
                ->action(function (): void {
                    $this->runWithFinalize(fn () => $this->create());
                }),
            $this->getCreateFormAction()
                ->label(__('purchase_invoice.save_as_draft'))
                ->authorize('create_purchase_invoice'),
            $this->getCancelFormAction(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['created_by'] = auth()->id();

        // Generate concurrency-safe invoice number.
        // The panel's databaseTransactions wraps the entire create flow,
        // so SequenceService's lockForUpdate is safe here.
        $data['invoice_number'] = SequenceService::make()->next(
            companyId: auth()->user()->company_id,
            type: SequenceType::PurchaseInvoice,
        );

        return $data;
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
                ->title(__('purchase_invoice.no_items_or_extras'))
                ->danger()
                ->send();

            $this->halt();
        }
    }

    /**
     * @throws Halt
     * @throws Cancel
     */
    protected function afterCreate(): void
    {
        $this->recalculateDraftDocument();
        $this->finalizeDocumentIfRequested();
    }

    /**
     * @throws Throwable
     */
    protected function recalculateDocumentTotals(Model $document): void
    {
        /** @var PurchaseInvoice $document */
        PurchaseInvoiceService::make()->recalculateTotals($document);
    }

    /**
     * @throws Throwable
     * @throws PurchaseInvoiceException
     */
    protected function finalizeDocument(Model $document): void
    {
        /** @var PurchaseInvoice $document */
        PurchaseInvoiceService::make()->finalize($document);
    }

    protected function finalizeDocumentPermission(): string
    {
        return 'finalize_purchase_invoice';
    }

    protected function documentTranslationFile(): string
    {
        return 'purchase_invoice';
    }
}
