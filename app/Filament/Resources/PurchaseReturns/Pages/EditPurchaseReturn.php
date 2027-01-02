<?php

namespace App\Filament\Resources\PurchaseReturns\Pages;

use App\Filament\Concerns\HandlesBusinessLogicExceptions;
use App\Filament\Concerns\SavesAndFinalizesDocument;
use App\Filament\Helpers\ReturnInactiveItemHelper;
use App\Filament\Resources\PurchaseReturns\PurchaseReturnResource;
use App\Filament\Resources\PurchaseReturns\Schemas\PurchaseReturnForm;
use App\Models\PurchaseReturn;
use App\Services\PurchaseInvoiceService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Cancel;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

class EditPurchaseReturn extends EditRecord
{
    use HandlesBusinessLogicExceptions;
    use SavesAndFinalizesDocument;

    protected static string $resource = PurchaseReturnResource::class;

    protected function getFormActions(): array
    {
        return [
            Action::make('finalize')
                ->label(__('purchase_return.finalize'))
                ->modalHeading(__('purchase_return.finalize_confirm_title'))
                ->modalDescription(fn (): string | HtmlString => PurchaseReturnForm::finalizeModalDescription(
                    baseDescription: __('purchase_return.finalize_confirm_body'),
                    inactiveItemNames: ReturnInactiveItemHelper::inactiveItemNamesFromFormItems((array) ($this->data['items'] ?? [])),
                ))
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->requiresConfirmation()
                ->authorize(['update_purchase_return', 'finalize_purchase_return'])
                ->mountUsing(function (): void {
                    $this->validateFormBeforeFinalizeConfirmation();
                })
                ->action(function (): void {
                    $this->runWithFinalize(fn () => $this->save());
                }),
            $this->getSaveFormAction()
                ->label(__('purchase_return.save_as_draft'))
                ->authorize('update_purchase_return'),
            $this->getCancelFormAction(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }

    /**
     * Prevent editing finalized returns or drafts belonging to an inactive store — redirect back to view.
     */
    public function mount(int | string $record): void
    {
        parent::mount($record);

        /** @var PurchaseReturn $return */
        $return = $this->record;

        if ($return->isFinalized() || ! ($return->store?->is_active ?? true)) {
            $this->redirect($this->getResource()::getUrl('view', ['record' => $return]));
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

        // Allow extra-items-only returns (e.g. restocking fee with no physical product return)
        if (! $hasItems && ! $hasExtraItems) {
            Notification::make()
                ->title(__('purchase_return.no_items_or_extras'))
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
        $this->finalizeDocumentIfRequested();
    }

    /**
     * @throws \Throwable
     */
    protected function recalculateDocumentTotals(Model $document): void
    {
        /** @var PurchaseReturn $document */
        PurchaseInvoiceService::make()->recalculateReturnTotals($document);
    }

    /**
     * @throws \Throwable
     */
    protected function finalizeDocument(Model $document): void
    {
        /** @var PurchaseReturn $document */
        PurchaseInvoiceService::make()->finalizeReturn($document);
    }

    protected function finalizeDocumentPermission(): string
    {
        return 'finalize_purchase_return';
    }

    protected function documentTranslationFile(): string
    {
        return 'purchase_return';
    }
}
