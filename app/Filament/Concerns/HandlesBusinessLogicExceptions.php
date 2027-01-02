<?php

namespace App\Filament\Concerns;

use App\Exceptions\BusinessLogicException;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Throwable;

/**
 * Converts uncaught `BusinessLogicException`s into clean danger toast notifications.
 *
 * Uses Livewire 3's built-in `exception{TraitName}` lifecycle hook instead of overriding
 * `handleRecordCreation()` / `handleRecordUpdate()`. Why?
 * - Filament v4 calls `$this->form->saveRelationships()` *inside* `getState()` — **before**
 *   `handleRecordUpdate()` on `EditRecord` and **after** `handleRecordCreation()` on
 *   `CreateRecord` — so wrapping only `handleRecordCreation()` / `handleRecordUpdate()`
 *   missed Repeater/relationship guard exceptions (e.g., `ProtectsFinalizedDocumentItem`).
 * - This single trait works across `CreateRecord`, `EditRecord`, `ListRecords`, `ManageRecords`,
 *   and `RelationManager` Livewire components (including modal `CreateAction` / `EditAction`,
 *   `saveRelationships()`, and `->after()` hooks) without overriding default Filament actions
 *   or coupling to Filament method signatures.
 * - `CompanyPanelProvider` enables `->databaseTransactions()`, so Filament's `CreateRecord::create()`,
 *   `EditRecord::save()`, and `InteractsWithActions::callMountedAction()` all catch `Throwable`,
 *   roll back the active database transaction, and re-throw — leaving the DB cleanly rolled back
 *   and any modal open before this hook runs.
 * - Non-`BusinessLogicException` errors are left untouched so real bugs still log and fail loudly.
 */
trait HandlesBusinessLogicExceptions
{
    /**
     * Livewire 3 trait exception hook invoked automatically when any action on the page throws.
     *
     * @param  Throwable  $e  The uncaught exception from the component action lifecycle.
     * @param  callable(): void  $stopPropagation  Halts exception propagation so Livewire returns HTTP 200.
     */
    public function exceptionHandlesBusinessLogicExceptions(Throwable $e, callable $stopPropagation): void
    {
        if (! $e instanceof BusinessLogicException) {
            return;
        }

        // Clear $this->record on Create pages so Livewire does not try to re-hydrate
        // a rolled-back model ID on subsequent requests and throw a 404.
        if ($this instanceof CreateRecord) {
            $this->record = null;
        }

        Notification::make()
            ->danger()
            ->title($e->getTitle())
            ->body($e->getMessage())
            ->send();

        $stopPropagation();
    }
}
