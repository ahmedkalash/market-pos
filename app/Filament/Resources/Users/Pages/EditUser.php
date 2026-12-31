<?php

namespace App\Filament\Resources\Users\Pages;

use App\Enums\Roles;
use App\Exceptions\DeletionException;
use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Services\SafeDeletionService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected bool $wasDeactivated = false;

    protected function getHeaderActions(): array
    {
        return [
            SafeDeleteAction::make(),
        ];
    }

    /**
     * Mutates the model data before it is filled into the edit form.
     * This acts as the bridge between Spatie's relationship and the standalone 'role' Select field.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var User $record */
        $record = $this->getRecord();

        // Extract the user's primary Spatie role and inject it into the form data for the UI
        $data['role'] = $record->getRoleNames()->first();

        return $data;
    }

    /**
     * Mutates the form data immediately before it is saved back to the database.
     * We use this to enforce multi-tenant structural rules.
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var User $authUser */
        $authUser = Auth::user();

        // 1. COMPANY-LEVEL STRUCTURAL DEFINITION:
        // By our business rules, if a user is promoted or edited to become a 'company_admin',
        // their store assignment must be wiped. They serve the whole company.
        if (isset($data['role']) && $data['role'] == Roles::COMPANY_ADMIN->value) {
            $data['store_id'] = null;
        }

        // 2. STORE-LEVEL ENFORCEMENT & IMMUTABILITY:
        // A store-level user (like a Store Manager) is strictly forbidden from transferring
        // staff to a different store. We forcefully reset the `store_id` back to the record's
        // current store to guard against malicious form injection.
        if ($authUser->isStoreLevel()) {
            $data['store_id'] = $this->getRecord()->store_id;
        }

        return $data;
    }

    protected function beforeSave(): void
    {
        $this->wasDeactivated = false;

        /** @var User $record */
        $record = $this->getRecord();
        $actor = Auth::user();
        $actor = $actor instanceof User ? $actor : null;

        $service = SafeDeletionService::make();

        $newActiveState = array_key_exists('is_active', $this->data)
            ? (bool) $this->data['is_active']
            : (bool) $record->is_active;

        try {
            if ($record->is_active && ! $newActiveState) {
                $service->assertCanDeactivateUser($record, $actor);
                $this->wasDeactivated = true;
            }

            $newRole = $this->data['role'] ?? null;
            if (is_string($newRole) && filled($newRole)) {
                $service->assertCanChangeUserRole($record, $newRole, $actor);
            }
        } catch (DeletionException $e) {
            Notification::make()
                ->danger()
                ->title($e->getTitle())
                ->body($e->getMessage())
                ->send();

            $this->wasDeactivated = false;
            $this->halt(true);
        }
    }

    /**
     * Hook that runs immediately after the updated User record is written to the database.
     * Used exclusively to handle manual Role synchronization and security actions (transfers).
     */
    protected function afterSave(): void
    {
        // Extract the role safely from the submitted form data
        $role = $this->data['role'] ?? null;
        /** @var User $record */
        $record = $this->record;

        if ($role) {
            $record->syncRoles([$role]);
        }

        if ($this->wasDeactivated) {
            SafeDeletionService::make()->revokeSessionsForUser((int) $record->id);
            $this->wasDeactivated = false;
        }
    }
}
