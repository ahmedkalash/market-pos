<?php

namespace App\Filament\Resources\PurchaseReturns\Pages;

use App\Enums\SequenceType;
use App\Filament\Concerns\HandlesBusinessLogicExceptions;
use App\Filament\Concerns\SavesAndFinalizesDocument;
use App\Filament\Helpers\ReturnInactiveItemHelper;
use App\Filament\Resources\PurchaseReturns\PurchaseReturnResource;
use App\Filament\Resources\PurchaseReturns\Schemas\PurchaseReturnForm;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Services\PurchaseInvoiceService;
use App\Services\SequenceService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Cancel;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Throwable;

/** @property PurchaseReturn|null $record */
class CreatePurchaseReturn extends CreateRecord
{
    use HandlesBusinessLogicExceptions;
    use SavesAndFinalizesDocument;

    protected static string $resource = PurchaseReturnResource::class;

    public function mount(): void
    {
        $originalInvoiceId = request()->integer('original_invoice_id');

        if ($originalInvoiceId > 0) {
            $originalInvoice = PurchaseInvoice::query()->with('store')->find($originalInvoiceId);

            if ($originalInvoice && ! ($originalInvoice->store?->is_active ?? false)) {
                Notification::make()
                    ->danger()
                    ->title(__('app.operation_failed'))
                    ->body(__('deletion.inactive_store_operation_not_allowed'))
                    ->send();

                $this->redirect(PurchaseReturnResource::getUrl('index'));

                return;
            }
        }

        parent::mount();
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('createAndFinalize')
                ->label(__('purchase_return.create_and_finalize'))
                ->requiresConfirmation()
                ->modalHeading(__('purchase_return.finalize_confirm_title'))
                ->modalDescription(fn (): string | HtmlString => PurchaseReturnForm::finalizeModalDescription(
                    baseDescription: __('purchase_return.finalize_confirm_body'),
                    inactiveItemNames: ReturnInactiveItemHelper::inactiveItemNamesFromFormItems((array) ($this->data['items'] ?? [])),
                ))
                ->authorize(['create_purchase_return', 'finalize_purchase_return'])
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->mountUsing(function (): void {
                    $this->validateFormBeforeFinalizeConfirmation();
                })
                ->action(function (): void {
                    $this->runWithFinalize(fn () => $this->create());
                }),
            $this->getCreateFormAction()
                ->label(__('purchase_return.save_as_draft'))
                ->authorize('create_purchase_return'),
            $this->getCancelFormAction(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['created_by'] = auth()->id();

        // Generate concurrency-safe return number
        $data['return_number'] = SequenceService::make()->next(
            companyId: auth()->user()->company_id,
            type: SequenceType::PurchaseReturn,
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
        /** @var PurchaseReturn $document */
        PurchaseInvoiceService::make()->recalculateReturnTotals($document);
    }

    /**
     * @throws Throwable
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
