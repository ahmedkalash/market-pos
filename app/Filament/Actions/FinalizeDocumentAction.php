<?php

namespace App\Filament\Actions;

use App\Contracts\FinalizableDocument;
use App\Enums\DocumentOperation;
use App\Filament\Concerns\HandlesDocumentOperationFailures;
use Filament\Actions\Action;
use Filament\Actions\Concerns\CanCustomizeProcess;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Reusable Filament action for finalizing draft back-office documents.
 *
 * Defaults: name `finalize`, confirmation modal, draft-only visibility, and safe rollback on failure.
 * Callers MUST supply `->using(...)`; on View pages, call `$record->refresh()` in `->after(...)`
 * if the service re-fetches the model with `lockForUpdate()`.
 *
 * Example:
 * ```php
 * FinalizeDocumentAction::make()
 *     ->authorize('finalize_sale_invoice')
 *     ->using(fn (SaleInvoice $record) => SaleInvoiceService::make()->finalize($record))
 *     ->successNotificationTitle(__('sale_invoice.finalize_success'))
 *     ->failureNotificationTitle(__('sale_invoice.finalize_failed'));
 * ```
 */
class FinalizeDocumentAction extends Action
{
    use CanCustomizeProcess;
    use HandlesDocumentOperationFailures;

    public static function getDefaultName(): ?string
    {
        return 'finalize';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('app.finalize'));
        $this->icon(Heroicon::OutlinedCheckBadge);
        $this->color('success');
        $this->requiresConfirmation();
        $this->successNotificationTitle(__('app.finalized_successfully'));
        $this->failureNotificationTitle(__('app.operation_failed'));
        $this->visible(static fn (FinalizableDocument & Model $record): bool => $record->isDraft() && ($record->store?->is_active ?? true));

        $this->action(function (FinalizableDocument & Model $record): void {
            // Guard upfront outside runDocumentOperation() so missing using() surfaces loudly
            // without exempting SPL LogicException subclasses (e.g. InvalidArgumentException) inside services.
            if ($this->using === null) {
                throw new LogicException('FinalizeDocumentAction requires using().');
            }

            $this->runDocumentOperation(
                operation: DocumentOperation::Finalize,
                document: $record,
                failureTitle: $this->getFailureNotificationTitle() ?? __('app.operation_failed'),
                callback: fn () => $this->process(null, ['record' => $record]),
            );

            $this->success();
        });
    }

    /**
     * Report the hosting Livewire page or table class in telemetry.
     */
    protected function documentOperationOrigin(): string
    {
        return $this->getLivewire()::class;
    }
}
