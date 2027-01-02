<?php

namespace App\Filament\Concerns\PosTerminal;

use App\Enums\SoundType;
use App\Exceptions\BusinessLogicException;
use App\Filament\Pages\PosTerminal;
use App\Support\ActiveStoreGuard;
use App\Support\RpcResponse;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/** @mixin PosTerminal */
trait InteractsWithPosExecution
{
    /**
     * Dispatch a sound cue event to the browser sound engine.
     */
    private function dispatchSound(SoundType $sound): void
    {
        $sound->dispatch($this);
    }

    /**
     * Resolve the localized error message if no store is selected or the selected store is inactive.
     */
    private function resolveInactiveStoreError(): ?string
    {
        if (! $this->storeId) {
            return __('pos.select_store_first');
        }

        if (! ActiveStoreGuard::isStoreActive((int) $this->storeId)) {
            return __('deletion.inactive_store_operation_not_allowed');
        }

        return null;
    }

    /**
     * Ensure an active store is selected and still active in the database, optionally dispatching a danger notification and error sound.
     */
    private function hasActiveStore(
        ?string $title = null,
        ?string $body = null,
        bool $sendNotification = true,
        bool $dispatchErrorSound = false,
    ): bool {
        $errorMessage = $this->resolveInactiveStoreError();

        if ($errorMessage === null) {
            return true;
        }

        if ($sendNotification) {
            $notification = Notification::make()
                ->danger()
                ->title($title ?? $errorMessage);

            $resolvedBody = $body ?? ($title !== null ? $errorMessage : null);

            if ($resolvedBody !== null) {
                $notification->body($resolvedBody);
            }

            $notification->send();
        }

        if ($dispatchErrorSound) {
            $this->dispatchSound(SoundType::Error);
        }

        return false;
    }

    /**
     * Execute a void Livewire POS action with standardized authorization, store validation,
     * conflict logging, and unexpected exception masking.
     *
     * @param  Closure(): void  $callback
     * @param  array<int, string>  $permissions
     * @param  array<string, mixed>  $context
     * @param  ?Closure(BusinessLogicException): void  $onBusinessLogicException
     */
    private function runPosAction(
        string $logLabel,
        string $failureTitle,
        Closure $callback,
        array $permissions = [],
        bool $requireStore = true,
        array $context = [],
        bool $dispatchErrorSound = true,
        ?Closure $onBusinessLogicException = null,
    ): void {
        if (! $this->authorizeAction($permissions, $failureTitle, dispatchErrorSound: $dispatchErrorSound)) {
            return;
        }

        if ($requireStore && ! $this->hasActiveStore($failureTitle, dispatchErrorSound: $dispatchErrorSound)) {
            return;
        }

        try {
            $callback();
        } catch (BusinessLogicException $e) {
            $this->handleBusinessLogicException($logLabel, $e, $context, $onBusinessLogicException);

            Notification::make()
                ->danger()
                ->title($e->getTitle())
                ->body($e->getMessage())
                ->send();

            if ($dispatchErrorSound) {
                $this->dispatchSound(SoundType::Error);
            }
        } catch (ValidationException $e) {
            Notification::make()
                ->danger()
                ->title($failureTitle)
                ->body($e->validator->errors()->first())
                ->send();

            if ($dispatchErrorSound) {
                $this->dispatchSound(SoundType::Error);
            }
        } catch (Throwable $e) {
            $this->logUnexpectedException("{$logLabel} Failed", $e, $context);

            Notification::make()
                ->danger()
                ->title($failureTitle)
                ->body(__('pos.unexpected_error'))
                ->send();

            if ($dispatchErrorSound) {
                $this->dispatchSound(SoundType::Error);
            }
        }
    }

    /**
     * Execute a POS RPC method with standardized authorization, store validation,
     * conflict logging, and unexpected exception masking.
     *
     * @param  array<int, string>  $permissions
     * @param  Closure(): array<string, mixed>  $callback
     * @param  array<string, mixed>  $context
     * @param  ?Closure(BusinessLogicException): void  $onBusinessLogicException
     * @return array<string, mixed>
     */
    private function runPosRpc(
        string $logLabel,
        array $permissions,
        Closure $callback,
        ?string $failureTitle = null,
        bool $requireStore = true,
        bool $notifyOnError = false,
        array $context = [],
        ?Closure $onBusinessLogicException = null,
    ): array {
        if (! $this->authorizeAction($permissions, $failureTitle, sendNotification: $notifyOnError)) {
            return RpcResponse::error(message: __('pos.unauthorized_action'));
        }

        if ($requireStore) {
            $storeError = $this->resolveInactiveStoreError();

            if ($storeError !== null) {
                if ($notifyOnError) {
                    Notification::make()
                        ->danger()
                        ->title($storeError)
                        ->send();
                }

                return RpcResponse::error(message: $storeError);
            }
        }

        try {
            return $callback();
        } catch (BusinessLogicException $e) {
            $this->handleBusinessLogicException($logLabel, $e, $context, $onBusinessLogicException);

            if ($notifyOnError) {
                Notification::make()
                    ->danger()
                    ->title($failureTitle ?? $e->getTitle())
                    ->body($e->getMessage())
                    ->send();
            }

            return RpcResponse::error(message: $e->getMessage());
        } catch (ValidationException $e) {
            return RpcResponse::fromValidator($e->validator);
        } catch (Throwable $e) {
            $this->logUnexpectedException("{$logLabel} Failed", $e, $context);

            if ($notifyOnError) {
                Notification::make()
                    ->danger()
                    ->title($failureTitle ?? __('pos.operation_failed'))
                    ->body(__('pos.unexpected_error'))
                    ->send();
            }

            return RpcResponse::error(message: __('pos.unexpected_error'));
        }
    }

    /**
     * Run optional domain recovery callback and log conflict-level warnings with merged context.
     *
     * @param  array<string, mixed>  $context
     * @param  ?Closure(BusinessLogicException): void  $onBusinessLogicException
     */
    private function handleBusinessLogicException(
        string $logLabel,
        BusinessLogicException $e,
        array $context = [],
        ?Closure $onBusinessLogicException = null,
    ): void {
        if ($onBusinessLogicException) {
            $onBusinessLogicException($e);
        }

        if ($e->isConflict()) {
            Log::warning("{$logLabel} Conflict", array_merge([
                'company_id' => $this->user->company_id,
                'store_id' => $this->storeId,
                'user_id' => $this->user->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ], $e->context(), $context));
        }
    }

    /**
     * Log an unexpected exception with structured multi-tenant context and forward it to Laravel's reporter.
     *
     * @param  array<string, mixed>  $extra
     */
    private function logUnexpectedException(string $contextLabel, Throwable $e, array $extra = []): void
    {
        Log::error($contextLabel, array_merge([
            'company_id' => $this->user->company_id,
            'store_id' => $this->storeId,
            'user_id' => $this->user->id,
            'exception' => $e::class,
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ], $extra));

        report($e);
    }
}
