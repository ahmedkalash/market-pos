<?php

namespace Tests\Unit;

use App\Exceptions\CashShiftException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\PurchaseInvoiceException;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\User;
use App\Support\FinalizeActionRunner;
use Error;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class FinalizeActionRunnerTest extends TestCase
{
    private function makeRecord(): SaleInvoice
    {
        $record = new SaleInvoice;
        $record->forceFill([
            'id' => 42,
            'company_id' => 7,
            'store_id' => 11,
        ]);

        return $record;
    }

    private function actAsUser(int $id = 99): void
    {
        $user = new User;
        $user->forceFill(['id' => $id, 'company_id' => 7]);
        Auth::setUser($user);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function popNotifications(): array
    {
        return session()->get('filament.notifications', []);
    }

    public function test_happy_path_executes_callback_without_logging_or_danger_notification(): void
    {
        $this->actAsUser();
        session()->forget('filament.notifications');

        Log::shouldReceive('warning')->never();
        Log::shouldReceive('error')->never();

        $executed = false;

        FinalizeActionRunner::run(
            callback: function () use (&$executed): void {
                $executed = true;
            },
            record: $this->makeRecord(),
            logContextPrefix: 'Sale Invoice Table',
            failureNotificationTitle: 'Finalization Failed',
        );

        $this->assertTrue($executed);
        $this->assertEmpty($this->popNotifications());
    }

    public function test_business_logic_exception_logs_warning_notifies_message_and_halts_with_rollback(): void
    {
        $this->actAsUser(55);
        session()->forget('filament.notifications');

        $record = $this->makeRecord();
        $exception = CashShiftException::openShiftRequired();

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(function (string $message, array $context) use ($record, $exception): bool {
                return $message === 'Sale Invoice Table Finalize Rejected'
                    && $context['company_id'] === $record->company_id
                    && $context['store_id'] === $record->store_id
                    && $context['record_type'] === SaleInvoice::class
                    && $context['record_id'] === $record->id
                    && $context['user_id'] === 55
                    && $context['exception'] === CashShiftException::class
                    && $context['message'] === $exception->getMessage();
            });
        Log::shouldReceive('error')->never();

        try {
            FinalizeActionRunner::run(
                callback: fn () => throw $exception,
                record: $record,
                logContextPrefix: 'Sale Invoice Table',
                failureNotificationTitle: 'Finalization Failed',
            );
            $this->fail('Expected Halt exception to be thrown.');
        } catch (Halt $halt) {
            $this->assertTrue($halt->shouldRollBackDatabaseTransaction());
        }

        $notifications = array_values($this->popNotifications());
        $this->assertCount(1, $notifications);
        $this->assertSame('Finalization Failed', $notifications[0]['title']);
        $this->assertSame($exception->getMessage(), $notifications[0]['body']);
        $this->assertSame('danger', $notifications[0]['status']);
    }

    public function test_insufficient_stock_exception_logs_warning_with_context_and_halts_with_rollback(): void
    {
        $this->actAsUser(55);
        session()->forget('filament.notifications');

        $record = $this->makeRecord();
        $variant = new ProductVariant;
        $variant->forceFill(['id' => 123]);
        $exception = new InsufficientStockException($variant, requested: 10.0, available: 2.0);

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(function (string $message, array $context) use ($exception): bool {
                return $message === 'Sale Invoice View Finalize Rejected'
                    && $context['exception'] === InsufficientStockException::class
                    && $context['message'] === $exception->getMessage()
                    && $context['variant_id'] === 123
                    && $context['requested'] === 10.0
                    && $context['available'] === 2.0;
            });
        Log::shouldReceive('error')->never();

        try {
            FinalizeActionRunner::run(
                callback: fn () => throw $exception,
                record: $record,
                logContextPrefix: 'Sale Invoice View',
                failureNotificationTitle: 'Finalization Failed',
            );
            $this->fail('Expected Halt exception to be thrown.');
        } catch (Halt $halt) {
            $this->assertTrue($halt->shouldRollBackDatabaseTransaction());
        }

        $notifications = array_values($this->popNotifications());
        $this->assertCount(1, $notifications);
        $this->assertSame($exception->getMessage(), $notifications[0]['body']);
        $this->assertSame('danger', $notifications[0]['status']);
    }

    public function test_purchase_invoice_exception_logs_warning_notifies_message_and_halts_with_rollback(): void
    {
        $this->actAsUser(55);
        session()->forget('filament.notifications');

        $record = $this->makeRecord();
        $exception = PurchaseInvoiceException::invoiceNoItemsOrExtras();
        $rollbackHookCalled = false;

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(function (string $message, array $context) use ($exception): bool {
                return $message === 'Purchase Invoice Table Finalize Rejected'
                    && $context['exception'] === PurchaseInvoiceException::class
                    && $context['message'] === $exception->getMessage();
            });
        Log::shouldReceive('error')->never();

        try {
            FinalizeActionRunner::run(
                callback: fn () => throw $exception,
                record: $record,
                logContextPrefix: 'Purchase Invoice Table',
                failureNotificationTitle: 'Purchase Finalize Failed',
                onRollback: function () use (&$rollbackHookCalled): void {
                    $rollbackHookCalled = true;
                },
            );
            $this->fail('Expected Halt exception to be thrown.');
        } catch (Halt $halt) {
            $this->assertTrue($halt->shouldRollBackDatabaseTransaction());
        }

        $this->assertTrue($rollbackHookCalled);
        $notifications = array_values($this->popNotifications());
        $this->assertCount(1, $notifications);
        $this->assertSame('Purchase Finalize Failed', $notifications[0]['title']);
        $this->assertSame($exception->getMessage(), $notifications[0]['body']);
        $this->assertSame('danger', $notifications[0]['status']);
    }

    public function test_raw_runtime_exception_logs_error_masks_message_and_invokes_on_rollback(): void
    {
        $this->actAsUser(55);
        session()->forget('filament.notifications');

        $record = $this->makeRecord();
        $secretError = 'SQLSTATE[42S02]: secret table missing';
        $rollbackHookCalled = false;

        Log::shouldReceive('warning')->never();
        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context) use ($secretError): bool {
                return $message === 'Sale Invoice Form Recalculate Failed'
                    && $context['exception'] === RuntimeException::class
                    && $context['error'] === $secretError
                    && is_string($context['trace']);
            });
        Log::shouldReceive('error')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, $secretError));

        try {
            FinalizeActionRunner::run(
                callback: fn () => throw new RuntimeException($secretError),
                record: $record,
                logContextPrefix: 'Sale Invoice Form',
                failureNotificationTitle: 'Recalculate Failed',
                operation: 'Recalculate',
                onRollback: function () use (&$rollbackHookCalled): void {
                    $rollbackHookCalled = true;
                },
            );
            $this->fail('Expected Halt exception to be thrown.');
        } catch (Halt $halt) {
            $this->assertTrue($halt->shouldRollBackDatabaseTransaction());
        }

        $this->assertTrue($rollbackHookCalled);
        $notifications = array_values($this->popNotifications());
        $this->assertCount(1, $notifications);
        $this->assertSame('Recalculate Failed', $notifications[0]['title']);
        $this->assertSame(__('pos.unexpected_error'), $notifications[0]['body']);
        $this->assertStringNotContainsString($secretError, $notifications[0]['body']);
        $this->assertSame('danger', $notifications[0]['status']);
    }

    public function test_unexpected_throwable_logs_error_masks_message_and_halts_with_rollback(): void
    {
        $this->actAsUser(55);
        session()->forget('filament.notifications');

        $record = $this->makeRecord();
        $secretError = 'SQLSTATE[HY000]: secret internal database detail';

        Log::shouldReceive('warning')->never();
        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context) use ($record, $secretError): bool {
                return $message === 'Sale Return Table Finalize Failed'
                    && $context['company_id'] === $record->company_id
                    && $context['store_id'] === $record->store_id
                    && $context['record_type'] === SaleInvoice::class
                    && $context['record_id'] === $record->id
                    && $context['user_id'] === 55
                    && $context['exception'] === Error::class
                    && $context['error'] === $secretError
                    && is_string($context['trace'])
                    && $context['trace'] !== '';
            });
        // report($e) also logs to the error channel via the exception handler
        Log::shouldReceive('error')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, $secretError));

        try {
            FinalizeActionRunner::run(
                callback: fn () => throw new Error($secretError),
                record: $record,
                logContextPrefix: 'Sale Return Table',
                failureNotificationTitle: 'Return Finalize Failed',
            );
            $this->fail('Expected Halt exception to be thrown.');
        } catch (Halt $halt) {
            $this->assertTrue($halt->shouldRollBackDatabaseTransaction());
        }

        $notifications = array_values($this->popNotifications());
        $this->assertCount(1, $notifications);
        $this->assertSame('Return Finalize Failed', $notifications[0]['title']);
        $this->assertSame(__('pos.unexpected_error'), $notifications[0]['body']);
        $this->assertStringNotContainsString($secretError, $notifications[0]['body']);
        $this->assertSame('danger', $notifications[0]['status']);
    }
}
