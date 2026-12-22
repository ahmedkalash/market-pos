<?php

namespace App\Support;

use App\Exceptions\BusinessLogicException;
use App\Exceptions\InsufficientStockException;
use Closure;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class FinalizeActionRunner
{
    /**
     * Execute a Filament Table or View finalize callback with consistent
     * structured logging, user notification, and transactional Halt rollback.
     *
     * @param  Closure(): void  $callback
     *
     * @throws Halt
     */
    public static function run(
        Closure $callback,
        Model $record,
        string $logContextPrefix,
        string $failureNotificationTitle,
    ): void {
        try {
            $callback();
        } catch (BusinessLogicException|InsufficientStockException|RuntimeException $e) {
            Log::warning("{$logContextPrefix} Finalize Rejected", [
                'company_id' => $record->getAttribute('company_id'),
                'store_id' => $record->getAttribute('store_id'),
                'record_type' => $record::class,
                'record_id' => $record->getKey(),
                'user_id' => Auth::id(),
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            Notification::make()
                ->title($failureNotificationTitle)
                ->body($e->getMessage())
                ->danger()
                ->send();

            throw (new Halt)->rollBackDatabaseTransaction(true);
        } catch (Throwable $e) {
            Log::error("{$logContextPrefix} Finalize Failed", [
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

            throw (new Halt)->rollBackDatabaseTransaction(true);
        }
    }
}
