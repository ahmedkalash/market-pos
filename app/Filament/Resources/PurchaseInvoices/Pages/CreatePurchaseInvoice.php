<?php

namespace App\Filament\Resources\PurchaseInvoices\Pages;

use App\Enums\SequenceType;
use App\Filament\Concerns\ValidatesBeforeFinalizeConfirmation;
use App\Filament\Resources\PurchaseInvoices\PurchaseInvoiceResource;
use App\Models\PurchaseInvoice;
use App\Services\PurchaseInvoiceService;
use App\Services\SequenceService;
use App\Support\FinalizeActionRunner;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Livewire\Attributes\Locked;

class CreatePurchaseInvoice extends CreateRecord
{
    use ValidatesBeforeFinalizeConfirmation;

    protected static string $resource = PurchaseInvoiceResource::class;

    #[Locked]
    public bool $shouldFinalize = false;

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
     */
    protected function afterCreate(): void
    {
        /** @var PurchaseInvoice $invoice */
        $invoice = $this->record;

        $clearRecord = function (): void {
            $this->record = null;
        };

        FinalizeActionRunner::run(
            callback: static fn () => PurchaseInvoiceService::make()->recalculateTotals($invoice),
            record: $invoice,
            logContextPrefix: 'Purchase Invoice Create',
            failureNotificationTitle: __('purchase_invoice.recalculate_failed'),
            operation: 'Recalculate',
            onRollback: $clearRecord,
        );

        if ($this->shouldFinalize) {
            $this->shouldFinalize = false;

            $this->authorize('finalize_purchase_invoice');
            FinalizeActionRunner::run(
                callback: static function () use ($invoice): void {
                    PurchaseInvoiceService::make()->finalize($invoice);

                    Notification::make()
                        ->success()
                        ->title(__('purchase_invoice.finalized_success'))
                        ->send();
                },
                record: $invoice,
                logContextPrefix: 'Purchase Invoice Create &',
                failureNotificationTitle: __('purchase_invoice.finalize_failed'),
                onRollback: $clearRecord,
            );
        }
    }
}
