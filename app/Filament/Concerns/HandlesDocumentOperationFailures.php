<?php

namespace App\Filament\Concerns;

use App\Contracts\FinalizableDocument;
use App\Enums\DocumentOperation;
use App\Exceptions\BusinessLogicException;
use App\Filament\Actions\FinalizeDocumentAction;
use Closure;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Cancel;
use Filament\Support\Exceptions\Halt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Shared failure, telemetry, and transaction-rollback boundary for document operations.
 *
 * Used by {@see FinalizeDocumentAction} and {@see SavesAndFinalizesDocument}.
 */
trait HandlesDocumentOperationFailures
{
    /**
     * Identifier of the Livewire component/page running the operation, used in logs.
     */
    abstract protected function documentOperationOrigin(): string;

    /**
     * Hook executed right before throwing a rollback Halt (e.g. resetting `$this->record` on Create pages).
     */
    protected function beforeDocumentOperationRollback(): void {}

    /**
     * Run a document operation with consistent error handling and rollback:
     * - BusinessLogicException: warning log, exception message toast, rollback Halt.
     * - Halt | Cancel | AuthorizationException: re-thrown untouched (preserves 403 / Filament flow).
     * - Throwable: context + single report(), masked app.unexpected_error toast, rollback Halt.
     *
     * @param  Closure(): mixed  $callback
     *
     * @throws Halt
     * @throws Cancel
     * @throws AuthorizationException
     */
    protected function runDocumentOperation(
        DocumentOperation $operation,
        FinalizableDocument & Model $document,
        string $failureTitle,
        Closure $callback,
    ): void {
        try {
            $callback();
        } catch (BusinessLogicException $e) {
            $baseContext = $this->buildDocumentOperationContext($operation, $document);

            Log::warning('Document operation rejected', array_merge(
                $e->context(),
                $baseContext,
                [
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ],
            ));

            $this->haltDocumentOperationWithFailure($failureTitle, $e->getMessage());
        } catch (Halt | Cancel | AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Context::add($this->buildDocumentOperationContext($operation, $document));
            report($e);

            $this->haltDocumentOperationWithFailure($failureTitle, __('app.unexpected_error'));
        }
    }

    /**
     * Build standardized telemetry metadata for warnings and exception reports.
     *
     * @return array{
     *     operation: string,
     *     document_type: class-string<FinalizableDocument&Model>,
     *     document_id: int|string|null,
     *     company_id: mixed,
     *     store_id: mixed,
     *     user_id: int|string|null,
     *     origin: string,
     * }
     */
    private function buildDocumentOperationContext(
        DocumentOperation $operation,
        FinalizableDocument & Model $document,
    ): array {
        return [
            'operation' => $operation->value,
            'document_type' => $document::class,
            'document_id' => $document->getKey(),
            'company_id' => $document->getAttribute('company_id'),
            'store_id' => $document->getAttribute('store_id'),
            'user_id' => Auth::id(),
            'origin' => $this->documentOperationOrigin(),
        ];
    }

    /**
     * Send a danger toast, run the pre-rollback hook, and halt with transaction rollback.
     *
     * @throws Halt
     */
    private function haltDocumentOperationWithFailure(string $title, string $body): never
    {
        Notification::make()
            ->title($title)
            ->body($body)
            ->danger()
            ->send();

        $this->beforeDocumentOperationRollback();

        throw (new Halt)->rollBackDatabaseTransaction(true);
    }
}
