<?php

namespace App\Filament\Actions;

use App\Exceptions\DeletionException;
use App\Models\User;
use App\Services\SafeDeletionService;
use Filament\Actions\DeleteBulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\LazyCollection;

/**
 * Reusable Filament bulk delete action implementing the partial-delete policy:
 * deletes all safe authorized records, skips blocked/unauthorized records cleanly,
 * and reports a localized summary notification.
 */
class SafeDeleteBulkAction extends DeleteBulkAction
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->fetchSelectedRecords(true);

        $this->action(function (): void {
            $actor = Auth::user();
            $actor = $actor instanceof User ? $actor : null;
            $livewire = $this->getLivewire();

            $resourceClass = (is_object($livewire) && method_exists($livewire, 'getResource'))
                ? $livewire::getResource()
                : null;

            $deletedCount = 0;
            $skippedLabels = [];

            $this->process(function (EloquentCollection | Collection | LazyCollection $records) use (
                $actor,
                $resourceClass,
                &$deletedCount,
                &$skippedLabels,
            ): void {
                $service = SafeDeletionService::make();

                foreach ($records as $record) {
                    if (! $record instanceof Model) {
                        continue;
                    }

                    if ($resourceClass !== null && ! $resourceClass::canDelete($record)) {
                        $skippedLabels[] = $this->resolveRecordLabel($record);

                        continue;
                    }

                    try {
                        $service->delete($record, $actor);
                        $deletedCount++;
                    } catch (DeletionException) {
                        $skippedLabels[] = $this->resolveRecordLabel($record);
                    }
                }
            });

            $this->notifyOutcome($deletedCount, $skippedLabels);
        });
    }

    /**
     * Send the appropriate bulk-delete outcome notification and halt if nothing could be deleted.
     *
     * @param  list<string>  $skippedLabels
     *
     * @throws Halt
     */
    private function notifyOutcome(int $deletedCount, array $skippedLabels): void
    {
        $skippedCount = count($skippedLabels);

        if ($deletedCount === 0 && $skippedCount === 0) {
            return;
        }

        $separator = app()->getLocale() === 'ar' ? '، ' : ', ';
        $formattedRecords = implode($separator, $skippedLabels);

        if ($deletedCount === 0) {
            Notification::make()
                ->danger()
                ->title(__('deletion.bulk_none_deleted_title'))
                ->body(__('deletion.bulk_none_deleted_body', [
                    'records' => $formattedRecords,
                ]))
                ->send();

            throw (new Halt)->rollBackDatabaseTransaction(true);
        }

        if ($skippedCount > 0) {
            Notification::make()
                ->warning()
                ->title(__('deletion.bulk_partial_title'))
                ->body(__('deletion.bulk_partial_body', [
                    'deleted' => $deletedCount,
                    'skipped' => $skippedCount,
                    'records' => $formattedRecords,
                ]))
                ->send();

            return;
        }

        $this->success();
    }

    private function resolveRecordLabel(Model $record): string
    {
        foreach (['name', 'invoice_number', 'return_number', 'email'] as $attribute) {
            $value = $record->getAttribute($attribute);
            if (is_string($value) && filled($value)) {
                return $value;
            }
        }

        $localizedName = $record->getAttribute(lang_suffix('name'))
            ?? $record->getAttribute('name_ar')
            ?? $record->getAttribute('name_en');

        if (is_string($localizedName) && filled($localizedName)) {
            return $localizedName;
        }

        return '#'.$record->getKey();
    }
}
