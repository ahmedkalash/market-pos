<?php

namespace App\Filament\Resources\Stores\Pages;

use App\Exceptions\DeletionException;
use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Resources\Stores\StoreResource;
use App\Models\Store;
use App\Models\User;
use App\Services\SafeDeletionService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Auth;

class EditStore extends EditRecord
{
    protected static string $resource = StoreResource::class;

    protected bool $wasDeactivated = false;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('toggleActive')
                ->label(fn (): string => $this->record->is_active ? __('app.deactivate') : __('app.activate'))
                ->icon(fn (): string => $this->record->is_active ? 'heroicon-m-x-circle' : 'heroicon-m-check-circle')
                ->color(fn (): string => $this->record->is_active ? 'danger' : 'success')
                ->requiresConfirmation()
                ->visible(fn (): bool => StoreResource::canEdit($this->record) && (Auth::user()?->isCompanyLevel() ?? false))
                ->action(function (): void {
                    /** @var Store $store */
                    $store = $this->record;
                    $actor = Auth::user();
                    $actor = $actor instanceof User ? $actor : null;

                    try {
                        if ($store->is_active) {
                            SafeDeletionService::make()->deactivate($store, $actor);
                        } else {
                            SafeDeletionService::make()->activate($store, $actor);
                        }
                    } catch (DeletionException $e) {
                        Notification::make()
                            ->danger()
                            ->title($e->getTitle())
                            ->body($e->getMessage())
                            ->send();

                        throw (new Halt)->rollBackDatabaseTransaction(true);
                    }

                    $store->refresh();
                    $this->refreshFormData(['is_active']);

                    Notification::make()
                        ->success()
                        ->title($store->is_active ? __('app.activated_successfully') : __('app.deactivated_successfully'))
                        ->send();
                }),
            SafeDeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var User|null $actor */
        $actor = Auth::user();
        if ($actor?->isStoreLevel()) {
            unset($data['is_active']);
        }

        return $data;
    }

    protected function beforeSave(): void
    {
        $this->wasDeactivated = false;

        /** @var Store $store */
        $store = $this->record;
        $newActiveState = array_key_exists('is_active', $this->data)
            ? (bool) $this->data['is_active']
            : (bool) $store->is_active;

        if ($store->is_active && ! $newActiveState) {
            $actor = Auth::user();
            $actor = $actor instanceof User ? $actor : null;

            try {
                SafeDeletionService::make()->assertCanDeactivateStore($store, $actor);
            } catch (DeletionException $e) {
                Notification::make()
                    ->danger()
                    ->title($e->getTitle())
                    ->body($e->getMessage())
                    ->send();

                $this->halt(true);
            }

            $this->wasDeactivated = true;
        }
    }

    protected function afterSave(): void
    {
        if ($this->wasDeactivated) {
            SafeDeletionService::make()->revokeSessionsForStore((int) $this->record->id);
            $this->wasDeactivated = false;
        }
    }
}
