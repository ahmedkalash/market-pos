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
        /** @var Store $store */
        $store = Store::query()
            ->whereKey($storeId)
            ->firstOrFail();

        if ($activeShift !== null) {
            return;
        }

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
        $salesRows = SaleInvoice::query()
            ->filterByCashShift($shift->id)
            ->finalized()
            ->selectRaw('payment_method, COUNT(*) as invoice_count, COALESCE(SUM(total_amount), 0) as total_sum')
            ->groupBy('payment_method')
            ->get();

        $salesByMethod = [];
        foreach (PaymentMethod::cases() as $paymentMethod) {
            $salesByMethod[$paymentMethod->value] = 0.0;
        }
        $totalSales = 0.0;
        $invoicesCount = 0;

        foreach ($salesRows as $row) {
            $rawMethod = $row->getRawOriginal('payment_method');
            $method = $rawMethod instanceof PaymentMethod
                ? $rawMethod
                : PaymentMethod::tryFrom((string) $rawMethod);
            $rowTotal = round((float) $row->total_sum, 2);

            if ($method !== null) {
                $salesByMethod[$method->value] = round(($salesByMethod[$method->value] ?? 0.0) + $rowTotal, 2);
            } else {
                Log::warning('Unrecognized payment_method encountered in CashShiftService::getShiftBreakdown', [
                    'company_id' => $shift->company_id,
                    'store_id' => $shift->store_id,
                    'cash_shift_id' => $shift->id,
                    'payment_method' => (string) $rawMethod,
                    'row_total' => $rowTotal,
                ]);
            }

            $totalSales = round($totalSales + $rowTotal, 2);
            $invoicesCount += (int) $row->invoice_count;
        }

        $movementRows = CashMovement::query()
            ->where('cash_shift_id', $shift->id)
            ->selectRaw('type, COUNT(*) as movement_count, COALESCE(SUM(amount), 0) as total_sum')
            ->groupBy('type')
            ->get();

        $movementsByType = [];
        foreach (CashMovementType::cases() as $movementType) {
            $movementsByType[$movementType->value] = 0.0;
        }
        $totalCashIn = 0.0;
        $totalCashOut = 0.0;
        $movementsCount = 0;

        foreach ($movementRows as $row) {
            $rawType = $row->getRawOriginal('type');
            $type = $rawType instanceof CashMovementType
                ? $rawType
                : CashMovementType::tryFrom((string) $rawType);
            $rowTotal = round((float) $row->total_sum, 2);

            if ($type !== null) {
                $movementsByType[$type->value] = round(($movementsByType[$type->value] ?? 0.0) + $rowTotal, 2);

                if ($type->isInflow()) {
                    $totalCashIn = round($totalCashIn + $rowTotal, 2);
                } else {
                    $totalCashOut = round($totalCashOut + $rowTotal, 2);
                }
            } else {
                Log::warning('Unrecognized cash_movement type encountered in CashShiftService::getShiftBreakdown', [
                    'company_id' => $shift->company_id,
                    'store_id' => $shift->store_id,
                    'cash_shift_id' => $shift->id,
                    'movement_type' => (string) $rawType,
                    'row_total' => $rowTotal,
                ]);
            }

            $movementsCount += (int) $row->movement_count;
        }

        $returnRows = SaleReturnInvoice::query()
            ->where('cash_shift_id', $shift->id)
            ->finalized()
            ->selectRaw('refund_method, refund_cash_source, COUNT(*) as return_count, COALESCE(SUM(total_refund_amount), 0) as total_sum')
            ->groupBy('refund_method', 'refund_cash_source')
            ->get();

        $cashRefundDrawer = 0.0;
        $cashRefundStoreSafe = 0.0;
        $cardRefunds = 0.0;
        $mobileWalletRefunds = 0.0;
        $instapayRefunds = 0.0;
        $totalRefunds = 0.0;
        $returnsCount = 0;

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

            if ($method === PaymentMethod::Cash) {
                if ($source === CashSource::Drawer) {
                    $cashRefundDrawer = round($cashRefundDrawer + $rowTotal, 2);
                } elseif ($source === CashSource::StoreSafe) {
                    $cashRefundStoreSafe = round($cashRefundStoreSafe + $rowTotal, 2);
                } else {
                    Log::warning('Unrecognized or missing refund_cash_source encountered in CashShiftService::getShiftBreakdown', [
                        'company_id' => $shift->company_id,
                        'store_id' => $shift->store_id,
                        'cash_shift_id' => $shift->id,
                        'refund_method' => (string) $rawMethod,
                        'refund_cash_source' => $rawSource === null ? null : (string) $rawSource,
                        'row_total' => $rowTotal,
                    ]);
                }
            } elseif ($method === PaymentMethod::Card) {
                $cardRefunds = round($cardRefunds + $rowTotal, 2);
            } elseif ($method === PaymentMethod::MobileWallet) {
                $mobileWalletRefunds = round($mobileWalletRefunds + $rowTotal, 2);
            } elseif ($method === PaymentMethod::Instapay) {
                $instapayRefunds = round($instapayRefunds + $rowTotal, 2);
            } elseif (filled($rawMethod)) {
                Log::warning('Unrecognized refund_method encountered in CashShiftService::getShiftBreakdown', [
                    'company_id' => $shift->company_id,
                    'store_id' => $shift->store_id,
                    'cash_shift_id' => $shift->id,
                    'refund_method' => (string) $rawMethod,
                    'refund_cash_source' => $rawSource === null ? null : (string) $rawSource,
                    'row_total' => $rowTotal,
                ]);
            }

            $totalRefunds = round($totalRefunds + $rowTotal, 2);
            $returnsCount += (int) $row->return_count;
        }

        $openingFloat = round((float) $shift->opening_float, 2);
        $cashSales = $salesByMethod[PaymentMethod::Cash->value];
        $cardSales = $salesByMethod[PaymentMethod::Card->value];
        $mobileWalletSales = $salesByMethod[PaymentMethod::MobileWallet->value];
        $instapaySales = $salesByMethod[PaymentMethod::Instapay->value];

        $cashIn = $movementsByType[CashMovementType::CashIn->value];
        $cashDrop = $movementsByType[CashMovementType::CashDrop->value];
        $pettyCashOut = $movementsByType[CashMovementType::PettyCashOut->value];
        $cashRefund = $movementsByType[CashMovementType::CashRefund->value];
        $netCashMovements = round($totalCashIn - $totalCashOut, 2);

        $expectedCash = round($openingFloat + $cashSales + $totalCashIn - $totalCashOut - $cashRefundDrawer, 2);

        return [
            'opening_float' => $openingFloat,
            'cash_sales' => $cashSales,
            'card_sales' => $cardSales,
            'mobile_wallet_sales' => $mobileWalletSales,
            'instapay_sales' => $instapaySales,
            'total_sales' => $totalSales,
            'invoices_count' => $invoicesCount,
            'cash_in' => $cashIn,
            'cash_drop' => $cashDrop,
            'petty_cash_out' => $pettyCashOut,
            'cash_refund' => $cashRefund,
            'total_cash_out' => $totalCashOut,
            'net_cash_movements' => $netCashMovements,
            'movements_count' => $movementsCount,
            'cash_refund_drawer' => $cashRefundDrawer,
            'cash_refund_store_safe' => $cashRefundStoreSafe,
            'card_refunds' => $cardRefunds,
            'mobile_wallet_refunds' => $mobileWalletRefunds,
            'instapay_refunds' => $instapayRefunds,
            'total_refunds' => $totalRefunds,
            'returns_count' => $returnsCount,
            'expected_cash' => $expectedCash,
            'actual_cash' => $shift->actual_cash !== null ? round((float) $shift->actual_cash, 2) : null,
            'variance' => $shift->variance !== null ? round((float) $shift->variance, 2) : null,
        ];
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
