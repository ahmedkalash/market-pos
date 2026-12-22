<?php

namespace App\Filament\Resources\SaleReturnInvoices\Pages;

use App\Enums\CashSource;
use App\Enums\PaymentMethod;
use App\Exceptions\BusinessLogicException;
use App\Filament\Concerns\ValidatesBeforeFinalizeConfirmation;
use App\Filament\Resources\SaleReturnInvoices\SaleReturnInvoiceResource;
use App\Filament\Resources\SaleReturnInvoices\Schemas\SaleReturnInvoiceForm;
use App\Models\SaleReturnInvoice;
use App\Services\SaleInvoiceService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Throwable;

class EditSaleReturnInvoice extends EditRecord
{
    use ValidatesBeforeFinalizeConfirmation;

    protected static string $resource = SaleReturnInvoiceResource::class;

    #[Locked]
    public bool $shouldFinalize = false;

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

    public function mount(int|string $record): void
    {
        parent::mount($record);

        abort_if($this->record->isFinalized(), 403, __('sale_return.cannot_edit_finalized'));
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
                ->modalDescription(fn (): string|HtmlString => SaleReturnInvoiceForm::finalizeModalDescription(
                    baseDescription: __('sale_return.finalize_confirm_body'),
                    storeId: $this->data['store_id'] ?? $this->record?->store_id,
                    refundMethod: $this->data['refund_method'] ?? $this->record?->refund_method,
                    refundCashSource: $this->data['refund_cash_source'] ?? $this->record?->refund_cash_source,
                ))
                ->authorize('finalize_sale_return')
                ->mountUsing(function (): void {
                    $this->validateFormBeforeFinalizeConfirmation();
                })
                ->action(function (): void {
                    $this->runWithFinalize(fn () => $this->save());
                }),
            DeleteAction::make()
                ->authorize('delete_sale_return'),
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
     */
    protected function afterSave(): void
    {
        /** @var SaleReturnInvoice $record */
        $record = $this->record;

        try {
            SaleInvoiceService::make()->recalculateReturnTotals($record);
        } catch (Throwable $e) {
            Notification::make()
                ->title(__('sale_return.recalculate_failed'))
                ->body($e->getMessage())
                ->danger()
                ->send();

            $this->halt(true);
        }

        if ($this->shouldFinalize) {
            $this->shouldFinalize = false;

            $this->authorize('finalize_sale_return');
            try {
                SaleInvoiceService::make()->finalizeReturn($record, userId: (int) Auth::id());

                Notification::make()
                    ->success()
                    ->title(__('sale_return.finalize_success'))
                    ->send();
            } catch (BusinessLogicException|\RuntimeException $e) {
                Log::warning('Sale Return Edit & Finalize Rejected', [
                    'company_id' => $record->company_id,
                    'store_id' => $record->store_id,
                    'return_id' => $record->id,
                    'user_id' => Auth::id(),
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);

                Notification::make()
                    ->title(__('sale_return.finalize_failed'))
                    ->body($e->getMessage())
                    ->danger()
                    ->send();

                $this->halt(true);
            } catch (Throwable $e) {
                Log::error('Sale Return Edit & Finalize Failed', [
                    'company_id' => $record->company_id,
                    'store_id' => $record->store_id,
                    'return_id' => $record->id,
                    'user_id' => Auth::id(),
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);

                report($e);

                Notification::make()
                    ->title(__('sale_return.finalize_failed'))
                    ->body(__('pos.unexpected_error'))
                    ->danger()
                    ->send();

                $this->halt(true);
            }
        }
    }
}
