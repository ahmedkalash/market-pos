<?php

namespace App\Filament\Concerns;

use App\Contracts\FinalizableDocument;
use App\Enums\DocumentOperation;
use Closure;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Cancel;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait SavesAndFinalizesDocument
{
    use HandlesDocumentOperationFailures;

    #[Locked]
    public bool $shouldFinalize = false;

    abstract protected function recalculateDocumentTotals(Model $document): void;

    abstract protected function finalizeDocument(Model $document): void;

    abstract protected function finalizeDocumentPermission(): string;

    abstract protected function documentTranslationFile(): string;

    /**
     * Validate the main page form before opening a finalize confirmation modal
     * so users see missing/invalid fields immediately instead of behind the modal backdrop.
     *
     * @throws ValidationException
     */
    protected function validateFormBeforeFinalizeConfirmation(): void
    {
        try {
            $this->form->validate();
        } catch (ValidationException $e) {
            Notification::make()
                ->danger()
                ->title(__('app.validation_error'))
                ->body($e->validator->errors()->first())
                ->send();

            throw $e;
        }
    }

    /**
     * Execute a finalize-enabled create/save call while guaranteeing `shouldFinalize`
     * is reset even if validation or business logic halts execution.
     */
    protected function runWithFinalize(Closure $callback): void
    {
        $this->shouldFinalize = true;

        try {
            $callback();
        } finally {
            $this->shouldFinalize = false;
        }
    }

    /**
     * @throws Halt
     * @throws Cancel
     */
    protected function recalculateDraftDocument(): void
    {
        /** @var FinalizableDocument&Model $document */
        $document = $this->record;

        $this->runDocumentOperation(
            operation: DocumentOperation::Recalculate,
            document: $document,
            failureTitle: __("{$this->documentTranslationFile()}.recalculate_failed"),
            callback: fn () => $this->recalculateDocumentTotals($document),
        );
    }

    /**
     * @throws Halt
     * @throws Cancel
     */
    protected function finalizeDocumentIfRequested(): void
    {
        if (! $this->shouldFinalize) {
            return;
        }

        $this->shouldFinalize = false;

        $this->authorize($this->finalizeDocumentPermission());

        /** @var FinalizableDocument&Model $document */
        $document = $this->record;

        $this->runDocumentOperation(
            operation: DocumentOperation::Finalize,
            document: $document,
            failureTitle: __("{$this->documentTranslationFile()}.finalize_failed"),
            callback: fn () => $this->finalizeDocument($document),
        );

        Notification::make()
            ->success()
            ->title(__("{$this->documentTranslationFile()}.finalize_success"))
            ->send();
    }

    protected function beforeDocumentOperationRollback(): void
    {
        if ($this instanceof CreateRecord) {
            $this->record = null;
        }
    }

    protected function documentOperationOrigin(): string
    {
        return static::class;
    }
}
