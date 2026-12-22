<?php

namespace App\Services;

use App\Enums\CashMovementType;
use App\Enums\CashShiftStatus;
use App\Enums\CashSource;
use App\Enums\PaymentMethod;
use App\Enums\SaleChannel;
use App\Exceptions\CashShiftException;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\SaleInvoice;
use App\Models\SaleReturnInvoice;
use App\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Manages POS cash shift lifecycles, drawer movements, and shift reconciliation.
 *
 * Designed as a stateless service for full Laravel Octane compatibility.
 */
class CashShiftService
{
    public static function make(): self
    {
        return app(static::class);
    }

    /**
     * Retrieve the currently open shift for a user in a specific store, if any.
     */
    public function getActiveShift(int $storeId, int $userId, bool $lockForUpdate = false): ?CashShift
    {
        return $this->activeShiftQuery($storeId, $userId)
            ->when($lockForUpdate, fn (Builder $query): Builder => $query->lockForUpdate())
            ->first();
    }

    /**
     * Lock and resolve the active shift for sale or return finalization, enforcing the store's channel open-shift rule.
     *
     * ### Transaction Boundary: Required Outer Transaction (Boundary: `required`)
     * - **Manages Transaction:** No. Must run inside an active checkout/finalization transaction so `lockForUpdate()` holds until commit.
     *
     * @throws CashShiftException If the store requires an open shift for the given channel and the user does not have one open.
     */
    public function resolveActiveShiftForCheckout(int $storeId, int $userId, SaleChannel $channel = SaleChannel::Pos): ?CashShift
    {
        $activeShift = $this->getActiveShift($storeId, $userId, lockForUpdate: true);

        $this->assertShiftRequirementMet($storeId, $activeShift, $channel);

        return $activeShift;
    }

    /**
     * Enforce the target store's open-shift setting for the specified sale channel.
     *
     * @throws CashShiftException If the store requires an open shift for the given channel and no active shift is provided.
     */
    public function assertShiftRequirementMet(int $storeId, ?CashShift $activeShift, SaleChannel $channel): void
    {
        if ($activeShift !== null) {
            return;
        }

        /** @var Store $store */
        $store = Store::query()
            ->whereKey($storeId)
            ->firstOrFail();

        if ($channel === SaleChannel::Pos && $store->requiresPosOpenShift()) {
            throw CashShiftException::openShiftRequired();
        }

        if ($channel === SaleChannel::BackOffice && $store->requiresBackOfficeOpenShift()) {
            throw CashShiftException::backOfficeOpenShiftRequired();
        }
    }

    /**
     * Build the base scoped query for a user's active open shift in a store.
     */
    private function activeShiftQuery(int $storeId, int $userId): Builder
    {
        return CashShift::query()
            ->filterByStore($storeId)
            ->forUser($userId)
            ->open();
    }

    /**
     * Open a new cash shift for a cashier in a store.
     *
     * ### Contract
     * - **Preconditions:** Caller must have an authenticated user and pass a valid, authorized `$storeId`
     *   within the user's company/store boundary (`BelongsToCompany` fills `company_id` on creation).
     * - **Postconditions:** Creates an open `CashShift` with `open_lock = 1` and `opened_at = now()`.
     *
     * ### Concurrency (Optimistic Unique-Constraint Guard)
     * You cannot `lockForUpdate()` a row that does not exist yet. If two simultaneous requests pass the
     * `exists()` check at the same millisecond, MySQL's `cash_shifts_open_lock_unique` index atomically
     * allows only one insert to succeed; catching `UniqueConstraintViolationException` translates the
     * losing request cleanly into `CashShiftException::alreadyHasOpenShift()`.
     *
     * @throws CashShiftException|\Throwable If opening float is invalid or an open shift already exists.
     */
    public function openShift(int $storeId, int $userId, float $openingFloat, ?string $notes = null): CashShift
    {
        if ($openingFloat < 0) {
            throw CashShiftException::invalidAmount();
        }

        $notes = filled($notes) ? trim($notes) : null;
        $roundedFloat = round($openingFloat, 2);

        try {
            return DB::transaction(function () use ($storeId, $userId, $roundedFloat, $notes): CashShift {
                if ($this->activeShiftQuery($storeId, $userId)->exists()) {
                    throw CashShiftException::alreadyHasOpenShift();
                }

                return CashShift::create([
                    'store_id' => $storeId,
                    'user_id' => $userId,
                    'status' => CashShiftStatus::Open,
                    'open_lock' => 1,
                    'opening_float' => $roundedFloat,
                    'opened_at' => now(),
                    'notes' => $notes,
                ]);
            });
        } catch (UniqueConstraintViolationException $e) {
            if (
                str_contains($e->getMessage(), 'cash_shifts_open_lock_unique')
                || $this->activeShiftQuery($storeId, $userId)->exists()
            ) {
                throw CashShiftException::alreadyHasOpenShift();
            }

            throw $e;
        }
    }

    /**
     * Record a manual cash inflow or outflow movement inside an open shift drawer.
     *
     * @throws CashShiftException|\Throwable If amount is non-positive or the shift is already closed.
     */
    public function recordMovement(CashShift $shift, int $userId, CashMovementType $type, float $amount, string $reason): CashMovement
    {
        $roundedAmount = round($amount, 2);

        if ($roundedAmount <= 0) {
            throw CashShiftException::invalidAmount();
        }

        $reason = trim($reason);

        return DB::transaction(function () use ($shift, $userId, $type, $roundedAmount, $reason): CashMovement {
            /** @var CashShift $lockedShift */
            $lockedShift = CashShift::query()
                ->whereKey($shift->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedShift->isClosed()) {
                throw CashShiftException::cannotModifyClosedShift();
            }

            return CashMovement::create([
                'company_id' => $lockedShift->company_id,
                'store_id' => $lockedShift->store_id,
                'cash_shift_id' => $lockedShift->id,
                'user_id' => $userId,
                'type' => $type,
                'amount' => $roundedAmount,
                'reason' => $reason,
            ]);
        });
    }

    /**
     * Compute real-time payment channel totals, movement totals, return refunds, and expected drawer cash for a shift.
     *
     * @return array{
     *     opening_float: float,
     *     cash_sales: float,
     *     card_sales: float,
     *     mobile_wallet_sales: float,
     *     instapay_sales: float,
     *     total_sales: float,
     *     invoices_count: int,
     *     cash_in: float,
     *     cash_drop: float,
     *     petty_cash_out: float,
     *     cash_refund: float,
     *     total_cash_out: float,
     *     net_cash_movements: float,
     *     movements_count: int,
     *     cash_refund_drawer: float,
     *     cash_refund_store_safe: float,
     *     card_refunds: float,
     *     mobile_wallet_refunds: float,
     *     instapay_refunds: float,
     *     total_refunds: float,
     *     returns_count: int,
     *     expected_cash: float,
     *     actual_cash: float|null,
     *     variance: float|null
     * }
     *  todo refactor
     */
    public function getShiftBreakdown(CashShift $shift): array
    {
        $sales = $this->summarizeSales($shift);
        $movements = $this->summarizeCashMovements($shift);
        $returns = $this->summarizeReturns($shift);

        $openingFloat = round((float) $shift->opening_float, 2);
        $cashSales = $sales['by_method'][PaymentMethod::Cash->value];
        $netCashMovements = round($movements['total_in'] - $movements['total_out'], 2);

        $expectedCash = round(
            $openingFloat
            + $cashSales
            + $movements['total_in']
            - $movements['total_out']
            - $returns['cash_drawer'],
            2
        );

        return [
            'opening_float' => $openingFloat,
            'cash_sales' => $cashSales,
            'card_sales' => $sales['by_method'][PaymentMethod::Card->value],
            'mobile_wallet_sales' => $sales['by_method'][PaymentMethod::MobileWallet->value],
            'instapay_sales' => $sales['by_method'][PaymentMethod::Instapay->value],
            'total_sales' => $sales['total'],
            'invoices_count' => $sales['count'],
            'cash_in' => $movements['by_type'][CashMovementType::CashIn->value],
            'cash_drop' => $movements['by_type'][CashMovementType::CashDrop->value],
            'petty_cash_out' => $movements['by_type'][CashMovementType::PettyCashOut->value],
            'cash_refund' => $movements['by_type'][CashMovementType::CashRefund->value],
            'total_cash_out' => $movements['total_out'],
            'net_cash_movements' => $netCashMovements,
            'movements_count' => $movements['count'],
            'cash_refund_drawer' => $returns['cash_drawer'],
            'cash_refund_store_safe' => $returns['cash_store_safe'],
            'card_refunds' => $returns['card'],
            'mobile_wallet_refunds' => $returns['mobile_wallet'],
            'instapay_refunds' => $returns['instapay'],
            'total_refunds' => $returns['total'],
            'returns_count' => $returns['count'],
            'expected_cash' => $expectedCash,
            'actual_cash' => $shift->actual_cash !== null ? round((float) $shift->actual_cash, 2) : null,
            'variance' => $shift->variance !== null ? round((float) $shift->variance, 2) : null,
        ];
    }

    /**
     * Aggregate finalized sales for the shift grouped by payment method.
     *
     * @return array{by_method: array<string, float>, total: float, count: int}
     */
    private function summarizeSales(CashShift $shift): array
    {
        $salesRows = SaleInvoice::query()
            ->filterByCashShift($shift->id)
            ->finalized()
            ->selectRaw('payment_method, COUNT(*) as invoice_count, COALESCE(SUM(total_amount), 0) as total_sum')
            ->groupBy('payment_method')
            ->get();

        $byMethod = [];
        foreach (PaymentMethod::cases() as $paymentMethod) {
            $byMethod[$paymentMethod->value] = 0.0;
        }
        $total = 0.0;
        $count = 0;

        foreach ($salesRows as $row) {
            $rawMethod = $row->getRawOriginal('payment_method');
            $method = $rawMethod instanceof PaymentMethod
                ? $rawMethod
                : PaymentMethod::tryFrom((string) $rawMethod);
            $rowTotal = round((float) $row->total_sum, 2);

            if ($method !== null) {
                $byMethod[$method->value] = round(($byMethod[$method->value] ?? 0.0) + $rowTotal, 2);
            } else {
                $this->logUnrecognizedBreakdownValue(
                    $shift,
                    'Unrecognized payment_method encountered in CashShiftService::getShiftBreakdown',
                    [
                        'payment_method' => (string) $rawMethod,
                        'row_total' => $rowTotal,
                    ]
                );
            }

            $total = round($total + $rowTotal, 2);
            $count += (int) $row->invoice_count;
        }

        return [
            'by_method' => $byMethod,
            'total' => $total,
            'count' => $count,
        ];
    }

    /**
     * Aggregate manual cash movements for the shift grouped by movement type.
     *
     * @return array{by_type: array<string, float>, total_in: float, total_out: float, count: int}
     */
    private function summarizeCashMovements(CashShift $shift): array
    {
        $movementRows = CashMovement::query()
            ->where('cash_shift_id', $shift->id)
            ->selectRaw('type, COUNT(*) as movement_count, COALESCE(SUM(amount), 0) as total_sum')
            ->groupBy('type')
            ->get();

        $byType = [];
        foreach (CashMovementType::cases() as $movementType) {
            $byType[$movementType->value] = 0.0;
        }
        $totalIn = 0.0;
        $totalOut = 0.0;
        $count = 0;

        foreach ($movementRows as $row) {
            $rawType = $row->getRawOriginal('type');
            $type = $rawType instanceof CashMovementType
                ? $rawType
                : CashMovementType::tryFrom((string) $rawType);
            $rowTotal = round((float) $row->total_sum, 2);

            if ($type !== null) {
                $byType[$type->value] = round(($byType[$type->value] ?? 0.0) + $rowTotal, 2);

                if ($type->isInflow()) {
                    $totalIn = round($totalIn + $rowTotal, 2);
                } else {
                    $totalOut = round($totalOut + $rowTotal, 2);
                }
            } else {
                $this->logUnrecognizedBreakdownValue(
                    $shift,
                    'Unrecognized cash_movement type encountered in CashShiftService::getShiftBreakdown',
                    [
                        'movement_type' => (string) $rawType,
                        'row_total' => $rowTotal,
                    ]
                );
            }

            $count += (int) $row->movement_count;
        }

        return [
            'by_type' => $byType,
            'total_in' => $totalIn,
            'total_out' => $totalOut,
            'count' => $count,
        ];
    }

    /**
     * Aggregate finalized sale returns for the shift grouped by refund method and cash source.
     *
     * @return array{cash_drawer: float, cash_store_safe: float, card: float, mobile_wallet: float, instapay: float, total: float, count: int}
     */
    private function summarizeReturns(CashShift $shift): array
    {
        $returnRows = SaleReturnInvoice::query()
            ->filterByCashShift($shift->id)
            ->finalized()
            ->selectRaw('refund_method, refund_cash_source, COUNT(*) as return_count, COALESCE(SUM(total_refund_amount), 0) as total_sum')
            ->groupBy('refund_method', 'refund_cash_source')
            ->get();

        $summary = [
            'cash_drawer' => 0.0,
            'cash_store_safe' => 0.0,
            'card' => 0.0,
            'mobile_wallet' => 0.0,
            'instapay' => 0.0,
            'total' => 0.0,
            'count' => 0,
        ];

        foreach ($returnRows as $row) {
            $rawMethod = $row->getRawOriginal('refund_method');
            $rawSource = $row->getRawOriginal('refund_cash_source');
            $method = $rawMethod instanceof PaymentMethod
                ? $rawMethod
                : (filled($rawMethod) ? PaymentMethod::tryFrom((string) $rawMethod) : null);
            $source = $rawSource instanceof CashSource
                ? $rawSource
                : (filled($rawSource) ? CashSource::tryFrom((string) $rawSource) : null);
            $rowTotal = round((float) $row->total_sum, 2);

            $bucket = match ($method) {
                PaymentMethod::Cash => match ($source) {
                    CashSource::Drawer => 'cash_drawer',
                    CashSource::StoreSafe => 'cash_store_safe',
                    default => null,
                },
                PaymentMethod::Card => 'card',
                PaymentMethod::MobileWallet => 'mobile_wallet',
                PaymentMethod::Instapay => 'instapay',
                default => null,
            };

            if ($bucket !== null) {
                $summary[$bucket] = round($summary[$bucket] + $rowTotal, 2);
            } elseif ($method === PaymentMethod::Cash) {
                $this->logUnrecognizedBreakdownValue(
                    $shift,
                    'Unrecognized or missing refund_cash_source encountered in CashShiftService::getShiftBreakdown',
                    [
                        'refund_method' => (string) $rawMethod,
                        'refund_cash_source' => $rawSource === null ? null : (string) $rawSource,
                        'row_total' => $rowTotal,
                    ]
                );
            } elseif (filled($rawMethod)) {
                $this->logUnrecognizedBreakdownValue(
                    $shift,
                    'Unrecognized refund_method encountered in CashShiftService::getShiftBreakdown',
                    [
                        'refund_method' => (string) $rawMethod,
                        'refund_cash_source' => $rawSource === null ? null : (string) $rawSource,
                        'row_total' => $rowTotal,
                    ]
                );
            }

            $summary['total'] = round($summary['total'] + $rowTotal, 2);
            $summary['count'] += (int) $row->return_count;
        }

        return $summary;
    }

    /**
     * Log a warning for unrecognized or missing enum values encountered while aggregating a shift breakdown.
     *
     * @param  array<string, mixed>  $context
     */
    private function logUnrecognizedBreakdownValue(CashShift $shift, string $message, array $context): void
    {
        Log::warning($message, array_merge([
            'company_id' => $shift->company_id,
            'store_id' => $shift->store_id,
            'cash_shift_id' => $shift->id,
        ], $context));
    }

    /**
     * Atomically lock and close an open shift, calculating expected cash and variance.
     *
     * @throws CashShiftException|\Throwable If actual cash is negative or the shift is already closed.
     */
    public function closeShift(CashShift $shift, int $closedByUserId, float $actualCash, ?string $notes = null): CashShift
    {
        if ($actualCash < 0) {
            throw CashShiftException::invalidAmount();
        }

        $roundedActual = round($actualCash, 2);
        $cleanClosingNotes = filled($notes) ? trim($notes) : null;

        return DB::transaction(function () use ($shift, $closedByUserId, $roundedActual, $cleanClosingNotes): CashShift {
            /** @var CashShift $lockedShift */
            $lockedShift = CashShift::query()
                ->whereKey($shift->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedShift->isClosed()) {
                throw CashShiftException::shiftAlreadyClosed();
            }

            $breakdown = $this->getShiftBreakdown($lockedShift);
            $expectedCash = $breakdown['expected_cash'];
            $variance = round($roundedActual - $expectedCash, 2);

            $mergedNotes = $lockedShift->notes;
            if ($cleanClosingNotes !== null) {
                $mergedNotes = filled($mergedNotes)
                    ? $mergedNotes."\n---\n".$cleanClosingNotes
                    : $cleanClosingNotes;
            }

            $lockedShift->update([
                'status' => CashShiftStatus::Closed,
                'open_lock' => null,
                'closed_by' => $closedByUserId,
                'closed_at' => now(),
                'expected_cash' => $expectedCash,
                'actual_cash' => $roundedActual,
                'variance' => $variance,
                'notes' => $mergedNotes,
            ]);

            return $lockedShift->fresh(['store', 'user', 'closedBy']);
        });
    }
}
