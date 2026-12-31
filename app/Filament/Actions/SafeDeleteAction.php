<?php

namespace App\Filament\Actions;

use App\Exceptions\DeletionException;
use App\Models\User;
use App\Services\SafeDeletionService;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Reusable Filament delete action that pre-validates dependencies via {@see SafeDeletionService},
 * preserving Spatie Media files and rolling back parent Filament transactions on blocked deletes.
 */
class SafeDeleteAction extends DeleteAction
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->action(function (): void {
            $actor = Auth::user();
            $actor = $actor instanceof User ? $actor : null;

            try {
                $result = $this->process(static function (Model $record) use ($actor): bool {
                    SafeDeletionService::make()->delete($record, $actor);

                    return true;
                });
            } catch (DeletionException $e) {
                Notification::make()
                    ->danger()
                    ->title($e->getTitle())
                    ->body($e->getMessage())
                    ->send();

                throw (new Halt)->rollBackDatabaseTransaction(true);
            }

            if (! $result) {
                $this->failure();

                return;
            }

            $this->success();
        });
    }
}
