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
        $this->visible(static fn (FinalizableDocument $record): bool => $record->isDraft());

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

    protected function documentOperationOrigin(): string
    {
        return $this->getLivewire()::class;
    }
}
