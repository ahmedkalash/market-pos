<?php

namespace App\Filament\Concerns;

use App\Contracts\FinalizableDocument;
use App\Enums\DocumentOperation;
use App\Exceptions\BusinessLogicException;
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

trait HandlesDocumentOperationFailures
{
    abstract protected function documentOperationOrigin(): string;

    protected function beforeDocumentOperationRollback(): void {}

    /**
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
     * @return array<string, mixed>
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
