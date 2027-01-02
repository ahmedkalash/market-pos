<?php

namespace App\Filament\Resources\SaleReturnInvoices\Pages;

use App\Enums\CashSource;
use App\Enums\PaymentMethod;
use App\Enums\SequenceType;
use App\Exceptions\CashShiftException;
use App\Exceptions\SaleReturnException;
use App\Filament\Concerns\HandlesBusinessLogicExceptions;
use App\Filament\Concerns\SavesAndFinalizesDocument;
use App\Filament\Helpers\ReturnInactiveItemHelper;
use App\Filament\Resources\SaleReturnInvoices\SaleReturnInvoiceResource;
use App\Filament\Resources\SaleReturnInvoices\Schemas\SaleReturnInvoiceForm;
use App\Models\SaleInvoice;
use App\Models\SaleReturnInvoice;
use App\Models\User;
use App\Services\SaleInvoiceService;
use App\Services\SequenceService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Cancel;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\On;
use Throwable;

/** @property SaleReturnInvoice|null $record */
class CreateSaleReturnInvoice extends CreateRecord
{
    use HandlesBusinessLogicExceptions;
    use SavesAndFinalizesDocument;

    protected static string $resource = SaleReturnInvoiceResource::class;

    public function mount(): void
    {
        $originalInvoiceId = request()->integer('original_invoice_id');

        if ($originalInvoiceId > 0) {
            $originalInvoice = SaleInvoice::query()->with('store')->find($originalInvoiceId);

            if ($originalInvoice && ! ($originalInvoice->store?->is_active ?? false)) {
                Notification::make()
                    ->danger()
                    ->title(__('app.operation_failed'))
                    ->body(__('deletion.inactive_store_operation_not_allowed'))
                    ->send();

                $this->redirect(SaleReturnInvoiceResource::getUrl('index'));

                return;
            }
        }

        parent::mount();
    }

    #[On('cash-shift-updated')]
    public function refreshCashShiftState(): void
    {
        $storeId = $this->data['store_id'] ?? Auth::user()?->store_id;
        $methodValue = SaleReturnInvoiceForm::normalizePaymentMethodValue($this->data['refund_method'] ?? null);

        if ($methodValue === PaymentMethod::Cash->value && SaleReturnInvoiceForm::hasActiveShiftForStore($storeId)) {
            if (blank($this->data['refund_cash_source'] ?? null)) {
                $this->data['refund_cash_source'] = CashSource::Drawer->value;
            }
        } else {
            $this->data['refund_cash_source'] = null;
        }
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('createAndFinalize')
                ->label(__('sale_return.create_and_finalize'))
                ->requiresConfirmation()
                ->modalHeading(__('sale_return.finalize_confirm_title'))
                ->modalDescription(fn (): string | HtmlString => SaleReturnInvoiceForm::finalizeModalDescription(
                    baseDescription: __('sale_return.finalize_confirm_body'),
                    storeId: $this->data['store_id'] ?? Auth::user()?->store_id,
                    refundMethod: $this->data['refund_method'] ?? null,
                    refundCashSource: $this->data['refund_cash_source'] ?? null,
                    inactiveItemNames: ReturnInactiveItemHelper::inactiveItemNamesFromFormItems((array) ($this->data['items'] ?? [])),
                ))
                ->authorize(['create_sale_return', 'finalize_sale_return']) // Assuming similar permissions pattern, Filament uses standard policy methods implicitly but here we can rely on standard policies or just authorize
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->mountUsing(function (): void {
                    $this->validateFormBeforeFinalizeConfirmation();
                })
                ->action(function (): void {
                    $this->runWithFinalize(fn () => $this->create());
                }),
            $this->getCreateFormAction()
                ->label(__('sale_return.save_as_draft')),
            $this->getCancelFormAction(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        /** @var User $user */
        $user = Auth::user();

        $data['created_by'] = $user->id;

        // Generate concurrency-safe return number
        $data['return_number'] = SequenceService::make()->next(
            companyId: $user->company_id,
            type: SequenceType::SaleReturn,
        );

        $storeId = $data['store_id'] ?? $user->store_id;
        $methodValue = SaleReturnInvoiceForm::normalizePaymentMethodValue($data['refund_method'] ?? null);
        if ($methodValue !== PaymentMethod::Cash->value || ! SaleReturnInvoiceForm::hasActiveShiftForStore($storeId)) {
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
        /** @var SaleReturnInvoice $document */
        SaleInvoiceService::make()->recalculateReturnTotals($document);
    }

    /**
     * @throws CashShiftException
     * @throws Throwable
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
