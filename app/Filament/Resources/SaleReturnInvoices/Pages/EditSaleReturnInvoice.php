<?php

namespace App\Filament\Resources\SaleReturnInvoices\Pages;

use App\Enums\CashSource;
use App\Enums\PaymentMethod;
use App\Exceptions\CashShiftException;
use App\Exceptions\SaleReturnException;
use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Concerns\HandlesBusinessLogicExceptions;
use App\Filament\Concerns\SavesAndFinalizesDocument;
use App\Filament\Helpers\ReturnInactiveItemHelper;
use App\Filament\Resources\SaleReturnInvoices\SaleReturnInvoiceResource;
use App\Filament\Resources\SaleReturnInvoices\Schemas\SaleReturnInvoiceForm;
use App\Models\SaleReturnInvoice;
use App\Services\SaleInvoiceService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Cancel;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\On;

class EditSaleReturnInvoice extends EditRecord
{
    use HandlesBusinessLogicExceptions;
    use SavesAndFinalizesDocument;

    protected static string $resource = SaleReturnInvoiceResource::class;

    #[On('cash-shift-updated')]
    public function refreshCashShiftState(): void
    {
        $storeId = $this->data['store_id'] ?? $this->record?->store_id ?? Auth::user()?->store_id;
        $methodValue = SaleReturnInvoiceForm::normalizePaymentMethodValue($this->data['refund_method'] ?? null);

        if ($methodValue !== PaymentMethod::Cash->value) {
            $this->data['refund_cash_source'] = null;

            return;
        }

        if (SaleReturnInvoiceForm::hasActiveShiftForStore($storeId) && blank($this->data['refund_cash_source'] ?? null)) {
            $this->data['refund_cash_source'] = CashSource::Drawer->value;
        }
    }

    public function mount(int | string $record): void
    {
        parent::mount($record);

        abort_if($this->record->isFinalized(), 403, __('sale_return.cannot_edit_finalized'));

        if (! ($this->record->store?->is_active ?? true)) {
            $this->redirect($this->getResource()::getUrl('view', ['record' => $this->record]));
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('finalize')
                ->label(__('app.finalize'))
                ->color('success')
                ->icon('heroicon-o-check-circle')
                ->requiresConfirmation()
                ->modalHeading(__('sale_return.finalize_confirm_title'))
                ->modalDescription(fn (): string | HtmlString => SaleReturnInvoiceForm::finalizeModalDescription(
                    baseDescription: __('sale_return.finalize_confirm_body'),
                    storeId: $this->data['store_id'] ?? $this->record?->store_id,
                    refundMethod: $this->data['refund_method'] ?? $this->record?->refund_method,
                    refundCashSource: $this->data['refund_cash_source'] ?? $this->record?->refund_cash_source,
                    inactiveItemNames: ReturnInactiveItemHelper::inactiveItemNamesFromFormItems((array) ($this->data['items'] ?? [])),
                ))
                ->authorize('finalize_sale_return')
                ->mountUsing(function (): void {
                    $this->validateFormBeforeFinalizeConfirmation();
                })
                ->action(function (): void {
                    $this->runWithFinalize(fn () => $this->save());
                }),
            SafeDeleteAction::make()
                ->authorize('delete_sale_return')
                ->visible(fn (SaleReturnInvoice $record): bool => $record->isDraft()),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $methodValue = SaleReturnInvoiceForm::normalizePaymentMethodValue($data['refund_method'] ?? null);

        if ($methodValue !== PaymentMethod::Cash->value) {
            $data['refund_cash_source'] = null;
        }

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
                ->title(__('sale_return.no_items_or_extras'))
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
        /** @var SaleReturnInvoice $document */
        SaleInvoiceService::make()->recalculateReturnTotals($document);
    }

    /**
     * @throws CashShiftException
     * @throws \Throwable
     * @throws SaleReturnException
     */
    protected function finalizeDocument(Model $document): void
    {
        /** @var SaleReturnInvoice $document */
        SaleInvoiceService::make()->finalizeReturn($document, userId: (int) Auth::id());
    }

    protected function finalizeDocumentPermission(): string
    {
        return 'finalize_sale_return';
    }

    protected function documentTranslationFile(): string
    {
        return 'sale_return';
    }
}
