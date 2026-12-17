<?php

namespace App\Services;

use App\Enums\CashMovementType;
use App\Enums\CashShiftStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\CashShiftException;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\SaleInvoice;
use App\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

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
     * Lock and resolve the active shift for POS checkout finalization, enforcing the store's open-shift rule.
     *
     * ### Transaction Boundary: Required Outer Transaction (Boundary: `required`)
     * - **Manages Transaction:** No. Must run inside an active checkout transaction so `lockForUpdate()` holds until finalization commits.
     *
     * @throws CashShiftException If the store requires an open shift and the cashier does not have one open.
     */
    public function resolveActiveShiftForCheckout(int $storeId, int $userId): ?CashShift
    {
        /** @var Store $store */
        $store = Store::query()
            ->whereKey($storeId)
            ->firstOrFail();

        $activeShift = $this->getActiveShift($storeId, $userId, lockForUpdate: true);

        if ($store->require_open_shift && ! $activeShift) {
            throw CashShiftException::openShiftRequired();
        }

        return $activeShift;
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
     * @throws CashShiftException|\Throwable If opening float is invalid or an open shift already exists.
     */
    public function openShift(int $storeId, int $userId, float $openingFloat, ?string $notes = null): CashShift
    {
        if ($openingFloat < 0) {
            throw CashShiftException::invalidAmount();
        }

        $notes = filled($notes) ? trim($notes) : null;
        $roundedFloat = round($openingFloat, 2);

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

    }

    /**
     * Record a manual cash inflow or outflow movement inside an open shift drawer.
     *
     * @throws CashShiftException|\Throwable If amount is non-positive or the shift is already closed.
     */
    public function recordMovement(CashShift $shift, int $userId, CashMovementType $type, float $amount, string $reason): CashMovement
    {
        if ($amount <= 0) {
            throw CashShiftException::invalidAmount();
        }

        $cleanReason = trim($reason);
        $roundedAmount = round($amount, 2);

        return DB::transaction(function () use ($shift, $userId, $type, $roundedAmount, $cleanReason): CashMovement {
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
                'reason' => $cleanReason,
            ]);
        });
    }

    /**
     * Compute real-time payment channel totals, movement totals, and expected drawer cash for a shift.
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
     *     expected_cash: float,
     *     actual_cash: float|null,
     *     variance: float|null
     * }
     */
    public function getShiftBreakdown(CashShift $shift): array
    {
        $salesRows = SaleInvoice::query()
            ->where('cash_shift_id', $shift->id)
            ->finalized()
            ->selectRaw('payment_method, COUNT(*) as invoice_count, COALESCE(SUM(total_amount), 0) as total_sum')
            ->groupBy('payment_method')
            ->get();

        $salesByMethod = [
            PaymentMethod::Cash->value => 0.0,
            PaymentMethod::Card->value => 0.0,
            PaymentMethod::MobileWallet->value => 0.0,
            PaymentMethod::Instapay->value => 0.0,
        ];
        $invoicesCount = 0;

        foreach ($salesRows as $row) {
            $methodKey = $row->payment_method instanceof PaymentMethod
                ? $row->payment_method->value
                : (string) $row->payment_method;

            if (array_key_exists($methodKey, $salesByMethod)) {
                $salesByMethod[$methodKey] = round((float) $row->total_sum, 2);
            }

            $invoicesCount += (int) $row->invoice_count;
        }

        $movementRows = CashMovement::query()
            ->where('cash_shift_id', $shift->id)
            ->selectRaw('type, COUNT(*) as movement_count, COALESCE(SUM(amount), 0) as total_sum')
            ->groupBy('type')
            ->get();

        $movementsByType = [
            CashMovementType::CashIn->value => 0.0,
            CashMovementType::CashDrop->value => 0.0,
            CashMovementType::PettyCashOut->value => 0.0,
            CashMovementType::CashRefund->value => 0.0,
        ];
        $movementsCount = 0;

        foreach ($movementRows as $row) {
            $typeKey = $row->type instanceof CashMovementType
                ? $row->type->value
                : (string) $row->type;

            if (array_key_exists($typeKey, $movementsByType)) {
                $movementsByType[$typeKey] = round((float) $row->total_sum, 2);
            }

            $movementsCount += (int) $row->movement_count;
        }

        $openingFloat = round((float) $shift->opening_float, 2);
        $cashSales = $salesByMethod[PaymentMethod::Cash->value];
        $cardSales = $salesByMethod[PaymentMethod::Card->value];
        $mobileWalletSales = $salesByMethod[PaymentMethod::MobileWallet->value];
        $instapaySales = $salesByMethod[PaymentMethod::Instapay->value];
        $totalSales = round($cashSales + $cardSales + $mobileWalletSales + $instapaySales, 2);

        $cashIn = $movementsByType[CashMovementType::CashIn->value];
        $cashDrop = $movementsByType[CashMovementType::CashDrop->value];
        $pettyCashOut = $movementsByType[CashMovementType::PettyCashOut->value];
        $cashRefund = $movementsByType[CashMovementType::CashRefund->value];
        $totalCashOut = round($cashDrop + $pettyCashOut + $cashRefund, 2);
        $netCashMovements = round($cashIn - $totalCashOut, 2);

        $expectedCash = round($openingFloat + $cashSales + $cashIn - $totalCashOut, 2);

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
