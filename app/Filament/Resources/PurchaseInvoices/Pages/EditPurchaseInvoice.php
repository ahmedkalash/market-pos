<?php

namespace App\Filament\Resources\PurchaseInvoices\Pages;

use App\Filament\Concerns\ValidatesBeforeFinalizeConfirmation;
use App\Filament\Resources\PurchaseInvoices\PurchaseInvoiceResource;
use App\Models\PurchaseInvoice;
use App\Services\PurchaseInvoiceService;
use App\Support\FinalizeActionRunner;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Livewire\Attributes\Locked;

class EditPurchaseInvoice extends EditRecord
{
    use ValidatesBeforeFinalizeConfirmation;

    protected static string $resource = PurchaseInvoiceResource::class;

    #[Locked]
    public bool $shouldFinalize = false;

    protected function getFormActions(): array
    {
        return [
            Action::make('finalize')
                ->label(__('purchase_invoice.finalize'))
                ->modalHeading(__('purchase_invoice.finalize_confirm_title') ?? __('purchase_invoice.finalize'))
                ->modalDescription(__('purchase_invoice.finalize_confirmation'))
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->requiresConfirmation()
                ->authorize('finalize_purchase_invoice')
                ->mountUsing(function (): void {
                    $this->validateFormBeforeFinalizeConfirmation();
                })
                ->action(function (): void {
                    $this->runWithFinalize(fn () => $this->save());
                }),
            $this->getSaveFormAction()
                ->label(__('purchase_invoice.save_as_draft'))
                ->authorize('update_purchase_invoice'),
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

        /** @var PurchaseInvoice $invoice */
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
                ->title(__('purchase_invoice.no_items_or_extras'))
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
        /** @var PurchaseInvoice $invoice */
        $invoice = $this->record;

        FinalizeActionRunner::run(
            callback: static fn () => PurchaseInvoiceService::make()->recalculateTotals($invoice),
            record: $invoice,
            logContextPrefix: 'Purchase Invoice Edit',
            failureNotificationTitle: __('purchase_invoice.recalculate_failed'),
            operation: 'Recalculate',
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
                logContextPrefix: 'Purchase Invoice Edit &',
                failureNotificationTitle: __('purchase_invoice.finalize_failed'),
            );
        }
    }
}
