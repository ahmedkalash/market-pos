<?php

namespace App\Filament\Resources\SaleReturnInvoices\Pages;

use App\Enums\CashSource;
use App\Enums\PaymentMethod;
use App\Enums\SequenceType;
use App\Exceptions\BusinessLogicException;
use App\Filament\Concerns\ValidatesBeforeFinalizeConfirmation;
use App\Filament\Resources\SaleReturnInvoices\SaleReturnInvoiceResource;
use App\Filament\Resources\SaleReturnInvoices\Schemas\SaleReturnInvoiceForm;
use App\Models\SaleReturnInvoice;
use App\Models\User;
use App\Services\SaleInvoiceService;
use App\Services\SequenceService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Throwable;

/** @property SaleReturnInvoice|null $record */
class CreateSaleReturnInvoice extends CreateRecord
{
    use ValidatesBeforeFinalizeConfirmation;

    protected static string $resource = SaleReturnInvoiceResource::class;

    #[Locked]
    public bool $shouldFinalize = false;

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
                ->modalDescription(__('sale_return.finalize_confirm_body'))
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
     */
    protected function afterCreate(): void
    {
        /** @var SaleReturnInvoice $return */
        $return = $this->record;

        try {
            SaleInvoiceService::make()->recalculateReturnTotals($return);
        } catch (Throwable $e) {
            Notification::make()
                ->title(__('sale_return.recalculate_failed'))
                ->body($e->getMessage())
                ->danger()
                ->send();

            $this->record = null;
            $this->halt(true);
        }

        if ($this->shouldFinalize) {
            $this->shouldFinalize = false;

            $this->authorize('finalize_sale_return');
            try {
                SaleInvoiceService::make()->finalizeReturn($return, userId: (int) Auth::id());

                Notification::make()
                    ->success()
                    ->title(__('sale_return.finalize_success'))
                    ->send();
            } catch (BusinessLogicException|\RuntimeException $e) {
                Log::warning('Sale Return Create & Finalize Rejected', [
                    'company_id' => $return->company_id,
                    'store_id' => $return->store_id,
                    'return_id' => $return->id,
                    'user_id' => Auth::id(),
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);

                Notification::make()
                    ->title(__('sale_return.finalize_failed'))
                    ->body($e->getMessage())
                    ->danger()
                    ->send();

                $this->record = null;
                $this->halt(true);
            } catch (Throwable $e) {
                Log::error('Sale Return Create & Finalize Failed', [
                    'company_id' => $return->company_id,
                    'store_id' => $return->store_id,
                    'return_id' => $return->id,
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

                $this->record = null;
                $this->halt(true);
            }
        }
    }
}
