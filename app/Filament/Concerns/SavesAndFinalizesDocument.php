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

/**
 * Shared "Save / Create" and "Save & Finalize" lifecycle for draft document pages.
 *
 * Call `recalculateDraftDocument()` then `finalizeDocumentIfRequested()` from `afterCreate()` / `afterSave()`
 * (call `$this->refreshFormData(...)` between them on Edit pages when needed).
 */
trait SavesAndFinalizesDocument
{
    use HandlesDocumentOperationFailures;

    /**
     * Server-locked flag indicating the current save/create should finalize immediately.
     */
    #[Locked]
    public bool $shouldFinalize = false;

    abstract protected function recalculateDocumentTotals(Model $document): void;

    abstract protected function finalizeDocument(Model $document): void;

    abstract protected function finalizeDocumentPermission(): string;

    /**
     * Base lang file name; resolves `{file}.recalculate_failed`, `{file}.finalize_failed`, and `{file}.finalize_success`.
     */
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
     * Recalculate draft totals; shows toast and rolls back on failure.
     *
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
     * Finalize the document when `$shouldFinalize` is set; authorizes, runs operation, and sends success toast.
     *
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

    /**
     * Reset `$this->record` on Create pages so Livewire does not 404 after transaction rollback.
     */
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
