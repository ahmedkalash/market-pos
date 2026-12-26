<?php

namespace App\Filament\Concerns\PosTerminal;

use App\Enums\CashMovementType;
use App\Exceptions\CashShiftException;
use App\Filament\Pages\PosTerminal;
use App\Models\CashShift;
use App\Models\Store;
use App\Services\CashShiftService;
use App\Support\RpcResponse;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

/** @mixin PosTerminal */
trait HandlesPosCashShifts
{
    #[Locked]
    public bool $requireOpenShift = false;

    #[Locked]
    public bool $backOfficeRequireOpenShift = false;

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $activeShift = null;

    /** @var array<int, array<string, mixed>> */
    #[Locked]
    public array $activeShiftMovements = [];

    /**
     * Open a new cash shift for the current user in the active store via RPC.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function openCashShift(array $data): array
    {
        return $this->runPosRpc(
            logLabel: 'POS Open Cash Shift',
            permissions: ['manage_own_cash_shift'],
            callback: function () use ($data): array {
                $validator = validator($data, [
                    'opening_float' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999.99'],
                    'notes' => ['nullable', 'string', 'max:1000'],
                ]);

                if ($validator->fails()) {
                    return RpcResponse::fromValidator($validator);
                }

                $validated = $this->sanitizeValidatedInput($validator->validated());

                CashShiftService::make()->openShift(
                    storeId: (int) $this->storeId,
                    userId: (int) $this->user->id,
                    openingFloat: (float) $validated['opening_float'],
                    notes: $validated['notes'] ?? null,
                );

                $this->refreshActiveShiftState();

                Notification::make()
                    ->success()
                    ->title(__('cash_shift.shift_opened_success'))
                    ->send();

                return RpcResponse::success(data: [
                    'shift' => $this->activeShift,
                    'movements' => $this->activeShiftMovements,
                ]);
            },
            onBusinessLogicException: fn () => $this->refreshActiveShiftState(),
        );
    }

    /**
     * Record a manual cash drawer movement inside the current open shift via RPC.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function recordCashMovement(array $data): array
    {
        $shiftId = null;
        $movementType = $data['type'] ?? null;

        return $this->runPosRpc(
            logLabel: 'POS Record Cash Movement',
            permissions: ['manage_own_cash_shift'],
            callback: function () use ($data, &$shiftId, &$movementType): array {
                $validator = validator($data, [
                    'type' => ['required', Rule::enum(CashMovementType::class)],
                    'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999.99'],
                    'reason' => ['required', 'string', 'max:255'],
                ]);

                if ($validator->fails()) {
                    return RpcResponse::fromValidator($validator);
                }

                $validated = $this->sanitizeValidatedInput($validator->validated());
                $movementType = $validated['type'] ?? null;

                $shift = CashShiftService::make()->getActiveShift(
                    storeId: (int) $this->storeId,
                    userId: (int) $this->user->id,
                );

                if (! $shift) {
                    throw CashShiftException::cannotModifyClosedShift();
                }

                $shiftId = $shift->id;

                CashShiftService::make()->recordMovement(
                    shift: $shift,
                    userId: (int) $this->user->id,
                    type: CashMovementType::from((string) $validated['type']),
                    amount: (float) $validated['amount'],
                    reason: (string) $validated['reason'],
                );

                $this->refreshActiveShiftState();

                Notification::make()
                    ->success()
                    ->title(__('cash_shift.movement_recorded_success'))
                    ->send();

                return RpcResponse::success(data: [
                    'movements' => $this->activeShiftMovements,
                ]);
            },
            context: [
                'shift_id' => &$shiftId,
                'movement_type' => &$movementType,
            ],
            onBusinessLogicException: fn () => $this->refreshActiveShiftState(),
        );
    }

    /**
     * Close the current user's open cash shift using blind physical cash count via RPC.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function closeCashShift(array $data): array
    {
        $shiftId = null;

        return $this->runPosRpc(
            logLabel: 'POS Close Cash Shift',
            permissions: ['manage_own_cash_shift'],
            callback: function () use ($data, &$shiftId): array {
                $validator = validator($data, [
                    'actual_cash' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999.99'],
                    'notes' => ['nullable', 'string', 'max:1000'],
                ]);

                if ($validator->fails()) {
                    return RpcResponse::fromValidator($validator);
                }

                $validated = $this->sanitizeValidatedInput($validator->validated());
                $service = CashShiftService::make();

                $shift = $service->getActiveShift(
                    storeId: (int) $this->storeId,
                    userId: (int) $this->user->id,
                );

                if (! $shift) {
                    throw CashShiftException::shiftAlreadyClosed();
                }

                $shiftId = $shift->id;

                $closedShift = $service->closeShift(
                    shift: $shift,
                    closedByUserId: (int) $this->user->id,
                    actualCash: (float) $validated['actual_cash'],
                    notes: $validated['notes'] ?? null,
                );

                $this->refreshActiveShiftState();

                $showSummary = $this->canViewShiftSummary;
                $summary = $showSummary ? $service->getShiftBreakdown($closedShift) : null;

                Notification::make()
                    ->success()
                    ->title(__('cash_shift.shift_closed_success'))
                    ->send();

                return RpcResponse::success(data: [
                    'shift_id' => $closedShift->id,
                    'show_summary' => $showSummary,
                    'summary' => $summary,
                ]);
            },
            context: ['shift_id' => &$shiftId],
            onBusinessLogicException: fn () => $this->refreshActiveShiftState(),
        );
    }

    /**
     * Synchronize active open shift and recent movement history for the current store and cashier.
     */
    private function refreshActiveShiftState(): void
    {
        if (! $this->storeId || ! Auth::check()) {
            $this->requireOpenShift = false;
            $this->backOfficeRequireOpenShift = false;
            $this->activeShift = null;
            $this->activeShiftMovements = [];

            return;
        }

        $storeSettings = Store::query()
            ->whereKey($this->storeId)
            ->first(['pos_require_open_shift', 'back_office_require_open_shift']);

        $this->requireOpenShift = (bool) ($storeSettings?->pos_require_open_shift ?? false);
        $this->backOfficeRequireOpenShift = (bool) ($storeSettings?->back_office_require_open_shift ?? false);

        /** @var CashShift|null $shift */
        $shift = CashShiftService::make()->getActiveShift(
            storeId: (int) $this->storeId,
            userId: (int) $this->user->id,
        );

        if (! $shift) {
            $this->activeShift = null;
            $this->activeShiftMovements = [];

            return;
        }

        $this->activeShift = [
            'id' => $shift->id,
            'opening_float' => (float) $shift->opening_float,
            'opened_at_time' => $shift->opened_at?->format('h:i A') ?? '',
            'opened_at_formatted' => $shift->opened_at?->format('d-m-Y h:i A') ?? '',
            'opened_at_human' => $shift->opened_at?->diffForHumans() ?? '',
            'notes' => $shift->notes,
        ];

        $this->activeShiftMovements = $shift->movements()
            ->with(['user:id,name'])
            ->latest('id')
            ->get()
            ->map(fn ($movement): array => [
                'id' => $movement->id,
                'type' => $movement->type->value,
                'type_label' => $movement->type->getLabel(),
                'direction' => $movement->type->direction(),
                'is_inflow' => $movement->type->isInflow(),
                'amount' => (float) $movement->amount,
                'reason' => $movement->reason,
                'user_name' => $movement->user?->name ?? __('app.unknown'),
                'created_at_formatted' => $movement->created_at?->format('d-m-Y h:i A') ?? '',
            ])
            ->values()
            ->all();
    }
}
