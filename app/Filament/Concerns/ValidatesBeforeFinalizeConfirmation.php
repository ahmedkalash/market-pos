<?php

namespace App\Filament\Concerns;

use Closure;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

trait ValidatesBeforeFinalizeConfirmation
{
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
}
