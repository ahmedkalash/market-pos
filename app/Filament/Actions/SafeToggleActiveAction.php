<?php

namespace App\Filament\Actions;

use App\Exceptions\DeletionException;
use App\Models\User;
use App\Services\SafeDeletionService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * Reusable, Octane-safe Filament confirmation action that activates or deactivates a record
 * through {@see SafeDeletionService}, rolling back parent Filament transactions on refusal
 * and refreshing `is_active` form state automatically when mounted on an {@see EditRecord} page.
 */
class SafeToggleActiveAction extends Action
{
    /**
     * Default the action name to `'toggleActive'` when omitted from `make()`.
     */
    public static function getDefaultName(): ?string
    {
        return 'toggleActive';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(static fn (Model $record): string => $record->getAttribute('is_active') ? __('app.deactivate') : __('app.activate'));
        $this->icon(static fn (Model $record): string => $record->getAttribute('is_active') ? 'heroicon-m-x-circle' : 'heroicon-m-check-circle');
        $this->color(static fn (Model $record): string => $record->getAttribute('is_active') ? 'danger' : 'success');
        $this->requiresConfirmation();

        $this->action(static function (Model $record, ?Component $livewire = null): void {
            /** @var User|null $actor */
            $actor = Auth::user();

            try {
                if ($record->getAttribute('is_active')) {
                    SafeDeletionService::make()->deactivate($record, $actor);
                } else {
                    SafeDeletionService::make()->activate($record, $actor);
                }
            } catch (DeletionException $e) {
                Notification::make()
                    ->danger()
                    ->title($e->getTitle())
                    ->body($e->getMessage())
                    ->send();

                throw (new Halt)->rollBackDatabaseTransaction(true);
            }

            $record->refresh();

            if ($livewire instanceof EditRecord) {
                $livewire->refreshFormData(['is_active']);
            }

            Notification::make()
                ->success()
                ->title($record->getAttribute('is_active') ? __('app.activated_successfully') : __('app.deactivated_successfully'))
                ->send();
        });
    }
}
