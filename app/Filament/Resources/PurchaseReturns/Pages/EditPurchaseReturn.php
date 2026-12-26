<?php

namespace App\Filament\Resources\PurchaseReturns\Pages;

use App\Filament\Concerns\ValidatesBeforeFinalizeConfirmation;
use App\Filament\Resources\PurchaseReturns\PurchaseReturnResource;
use App\Models\PurchaseReturn;
use App\Services\PurchaseInvoiceService;
use App\Support\FinalizeActionRunner;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Livewire\Attributes\Locked;

class EditPurchaseReturn extends EditRecord
{
    use ValidatesBeforeFinalizeConfirmation;

    protected static string $resource = PurchaseReturnResource::class;

    #[Locked]
    public bool $shouldFinalize = false;

    protected function getFormActions(): array
    {
        return [
            Action::make('finalize')
                ->label(__('purchase_return.finalize'))
                ->modalHeading(__('purchase_return.finalize_confirm_title'))
                ->modalDescription(__('purchase_return.finalize_confirm_body'))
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
     * Prevent editing finalized returns — redirect back to view.
     */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        /** @var PurchaseReturn $return */
        $return = $this->record;

        if ($return->isFinalized()) {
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
     */
    protected function afterSave(): void
    {
        /** @var PurchaseReturn $return */
        $return = $this->record;

        FinalizeActionRunner::run(
            callback: static fn () => PurchaseInvoiceService::make()->recalculateReturnTotals($return),
            record: $return,
            logContextPrefix: 'Purchase Return Edit',
            failureNotificationTitle: __('purchase_return.recalculate_failed'),
            operation: 'Recalculate',
        );

        if ($this->shouldFinalize) {
            $this->shouldFinalize = false;

            $this->authorize('finalize_purchase_return');
            FinalizeActionRunner::run(
                callback: static function () use ($return): void {
                    PurchaseInvoiceService::make()->finalizeReturn($return);

                    Notification::make()
                        ->success()
                        ->title(__('purchase_return.finalize_success'))
                        ->send();
                },
                record: $return,
                logContextPrefix: 'Purchase Return Edit &',
                failureNotificationTitle: __('purchase_return.finalize_failed'),
            );
        }
    }
}
