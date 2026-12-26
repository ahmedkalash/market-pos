<?php

namespace App\Support;

use App\Exceptions\BusinessLogicException;
use Closure;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class FinalizeActionRunner
{
    /**
     * Execute a Filament Table, View, or Page lifecycle callback with consistent
     * structured logging, user notification, and transactional Halt rollback.
     *
     * @param  Closure(): void  $callback
     * @param  ?Closure(): void  $onRollback
     *
     * @throws Halt
     */
    public static function run(
        Closure $callback,
        Model $record,
        string $logContextPrefix,
        string $failureNotificationTitle,
        string $operation = 'Finalize',
        ?Closure $onRollback = null,
    ): void {
        try {
            $callback();
        } catch (BusinessLogicException $e) {
            Log::warning("{$logContextPrefix} {$operation} Rejected", array_merge([
                'company_id' => $record->getAttribute('company_id'),
                'store_id' => $record->getAttribute('store_id'),
                'record_type' => $record::class,
                'record_id' => $record->getKey(),
                'user_id' => Auth::id(),
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ], $e->context()));

            Notification::make()
                ->title($failureNotificationTitle)
                ->body($e->getMessage())
                ->danger()
                ->send();

            if ($onRollback) {
                $onRollback();
            }

            throw (new Halt)->rollBackDatabaseTransaction(true);
        } catch (Throwable $e) {
            Log::error("{$logContextPrefix} {$operation} Failed", [
                'company_id' => $record->getAttribute('company_id'),
                'store_id' => $record->getAttribute('store_id'),
                'record_type' => $record::class,
                'record_id' => $record->getKey(),
                'user_id' => Auth::id(),
                'exception' => $e::class,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            report($e);

            Notification::make()
                ->title($failureNotificationTitle)
                ->body(__('pos.unexpected_error'))
                ->danger()
                ->send();

            if ($onRollback) {
                $onRollback();
            }

            throw (new Halt)->rollBackDatabaseTransaction(true);
        }
    }
}
