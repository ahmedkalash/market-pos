<?php

namespace App\Livewire;

use App\Enums\CashMovementType;
use App\Exceptions\BusinessLogicException;
use App\Exceptions\CashShiftException;
use App\Filament\Resources\CashShifts\CashShiftResource;
use App\Models\CashShift;
use App\Models\Store;
use App\Models\User;
use App\Services\CashShiftService;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;
use Throwable;

class HeaderCashShiftSwitcher extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    /**
     * @return Collection<int, CashShift>
     */
    #[Computed]
    public function openShifts(): Collection
    {
        $user = $this->authenticatedUser();

        if (! $user || ! $user->can('manage_own_cash_shift')) {
            return collect();
        }

        return CashShift::query()
            ->forUser((int) $user->id)
            ->open()
            ->with('store:id,name_en,name_ar')
            ->latest('opened_at')
            ->get();
    }

    #[Computed]
    public function canOpenAnotherStoreShift(): bool
    {
        $user = $this->authenticatedUser();

        if (! $user || ! $user->can('manage_own_cash_shift')) {
            return false;
        }

        if ($user->isStoreLevel()) {
            return $this->openShifts->isEmpty();
        }

        return Store::query()
            ->active()
            ->whereNotIn('id', $this->openShifts->pluck('store_id'))
            ->exists();
    }

    #[Computed]
    public function currencySymbol(): string
    {
        return $this->authenticatedUser()?->loadMissing('company')?->company?->currency_symbol ?? '$';
    }

    #[On('cash-shift-updated')]
    public function refreshShifts(): void
    {
        unset($this->openShifts, $this->canOpenAnotherStoreShift);
    }

    public function openShiftAction(): Action
    {
        return Action::make('openShift')
            ->label(__('cash_shift.open_shift'))
            ->modalHeading(__('cash_shift.open_shift'))
            ->modalSubmitActionLabel(__('cash_shift.open_shift'))
            ->icon(Heroicon::OutlinedPlayCircle)
            ->color('success')
            ->authorize('manage_own_cash_shift')
            ->schema(function (): array {
                $user = $this->authenticatedUser();
                $isCompanyLevel = $user?->isCompanyLevel() ?? false;
                $availableStores = $isCompanyLevel
                    ? Store::query()
                        ->active()
                        ->whereNotIn('id', $this->openShifts->pluck('store_id'))
                        ->get(['id', 'name_en', 'name_ar'])
                    : collect();
                $nameColumn = lang_suffix('name');
                $storeOptions = $availableStores->pluck($nameColumn, 'id')->toArray();

                return [
                    Select::make('store_id')
                        ->label(__('cash_shift.select_store_for_shift'))
                        ->helperText(__('cash_shift.helpers.header_store_id'))
                        ->options($storeOptions)
                        ->searchable()
                        ->native(false)
                        ->visible($isCompanyLevel)
                        ->required($isCompanyLevel)
                        ->default(fn (): ?int => $user ? $this->resolveDefaultStoreId($user, array_keys($storeOptions)) : null),

                    TextInput::make('opening_float')
                        ->label(__('cash_shift.opening_float'))
                        ->helperText(__('cash_shift.helpers.header_opening_float'))
                        ->prefix($this->currencySymbol.' ')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(999999999.99)
                        ->rules(['decimal:0,2'])
                        ->default('0.00')
                        ->required(),

                    Textarea::make('notes')
                        ->label(__('cash_shift.notes'))
                        ->helperText(__('cash_shift.helpers.header_opening_notes'))
                        ->rows(2)
                        ->maxLength(1000),
                ];
            })
            ->action(function (array $data): void {
                $user = $this->authenticatedUser();
                if (! $user) {
                    return;
                }

                $storeId = $user->isCompanyLevel()
                    ? (int) ($data['store_id'] ?? 0)
                    : (int) $user->store_id;

                if ($storeId <= 0 || ! Store::query()->whereKey($storeId)->exists()) {
                    Notification::make()
                        ->danger()
                        ->title(__('cash_shift.open_shift_failed'))
                        ->body(__('pos.store_not_found'))
                        ->send();

                    throw (new Halt)->rollBackDatabaseTransaction(true);
                }

                $notes = filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null;

                try {
                    CashShiftService::make()->openShift(
                        storeId: $storeId,
                        userId: (int) $user->id,
                        openingFloat: (float) $data['opening_float'],
                        notes: $notes,
                    );

                    if ($user->isCompanyLevel()) {
                        session()->put($this->selectedStoreSessionKey($user), $storeId);
                    }

                    unset($this->openShifts, $this->canOpenAnotherStoreShift);
                    $this->dispatch('cash-shift-updated');

                    Notification::make()
                        ->success()
                        ->title(__('cash_shift.shift_opened_success'))
                        ->send();
                } catch (BusinessLogicException $e) {
                    Log::warning('Header Open Cash Shift Conflict', [
                        'company_id' => $user->company_id,
                        'store_id' => $storeId,
                        'user_id' => $user->id,
                        'exception' => $e::class,
                        'message' => $e->getMessage(),
                    ]);

                    Notification::make()
                        ->danger()
                        ->title(__('cash_shift.open_shift_failed'))
                        ->body($e->getMessage())
                        ->send();

                    throw (new Halt)->rollBackDatabaseTransaction(true);
                } catch (Throwable $e) {
                    Log::error('Header Open Cash Shift Failed', [
                        'company_id' => $user->company_id,
                        'store_id' => $storeId,
                        'user_id' => $user->id,
                        'exception' => $e::class,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ]);

                    report($e);

                    Notification::make()
                        ->danger()
                        ->title(__('cash_shift.open_shift_failed'))
                        ->body(__('pos.unexpected_error'))
                        ->send();

                    throw (new Halt)->rollBackDatabaseTransaction(true);
                }
            });
    }

    public function recordMovementAction(): Action
    {
        return Action::make('recordMovement')
            ->label(__('cash_shift.record_movement'))
            ->modalHeading(fn (array $arguments): string => $this->formatActionModalHeading(__('cash_shift.record_movement'), $arguments))
            ->modalSubmitActionLabel(__('cash_shift.record_movement'))
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->color('primary')
            ->authorize('manage_own_cash_shift')
            ->schema([
                Select::make('type')
                    ->label(__('cash_shift.movement_type'))
                    ->options(CashMovementType::class)
                    ->required()
                    ->native(false)
                    ->live()
                    ->helperText(function (Get $get): string {
                        $rawType = $get('type');
                        $value = $rawType instanceof CashMovementType ? $rawType->value : (string) $rawType;

                        return $value === CashMovementType::CashRefund->value
                            ? __('cash_shift.cash_refund_manual_helper')
                            : __('cash_shift.helpers.header_movement_type');
                    }),

                TextInput::make('amount')
                    ->label(__('cash_shift.amount'))
                    ->helperText(__('cash_shift.helpers.header_movement_amount'))
                    ->prefix($this->currencySymbol.' ')
                    ->numeric()
                    ->minValue(0.01)
                    ->maxValue(999999999.99)
                    ->rules(['decimal:0,2'])
                    ->required(),

                TextInput::make('reason')
                    ->label(__('cash_shift.reason'))
                    ->helperText(__('cash_shift.helpers.header_movement_reason'))
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (array $data, array $arguments): void {
                $user = $this->authenticatedUser();
                if (! $user) {
                    return;
                }

                $shiftId = filled($arguments['shift_id'] ?? null) ? (int) $arguments['shift_id'] : null;
                $shift = null;

                try {
                    $shiftId = $this->resolveActionShiftId($arguments, __('cash_shift.record_movement_failed'));

                    $shift = CashShift::query()
                        ->forUser((int) $user->id)
                        ->open()
                        ->whereKey($shiftId)
                        ->first();

                    if (! $shift) {
                        throw CashShiftException::cannotModifyClosedShift();
                    }

                    $type = $data['type'] instanceof CashMovementType
                        ? $data['type']
                        : CashMovementType::from((string) $data['type']);

                    CashShiftService::make()->recordMovement(
                        shift: $shift,
                        userId: (int) $user->id,
                        type: $type,
                        amount: (float) $data['amount'],
                        reason: trim((string) $data['reason']),
                    );

                    unset($this->openShifts);
                    $this->dispatch('cash-shift-updated');

                    Notification::make()
                        ->success()
                        ->title(__('cash_shift.movement_recorded_success'))
                        ->send();
                } catch (BusinessLogicException $e) {
                    Log::warning('Header Record Cash Movement Conflict', [
                        'company_id' => $user->company_id,
                        'store_id' => $shift?->store_id,
                        'shift_id' => $shiftId,
                        'user_id' => $user->id,
                        'exception' => $e::class,
                        'message' => $e->getMessage(),
                    ]);

                    Notification::make()
                        ->danger()
                        ->title(__('cash_shift.record_movement_failed'))
                        ->body($e->getMessage())
                        ->send();

                    throw (new Halt)->rollBackDatabaseTransaction(true);
                } catch (Throwable $e) {
                    Log::error('Header Record Cash Movement Failed', [
                        'company_id' => $user->company_id,
                        'store_id' => $shift?->store_id,
                        'shift_id' => $shiftId,
                        'user_id' => $user->id,
                        'exception' => $e::class,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ]);

                    report($e);

                    Notification::make()
                        ->danger()
                        ->title(__('cash_shift.record_movement_failed'))
                        ->body(__('pos.unexpected_error'))
                        ->send();

                    throw (new Halt)->rollBackDatabaseTransaction(true);
                }
            });
    }

    public function closeShiftAction(): Action
    {
        return Action::make('closeShift')
            ->label(__('cash_shift.close_shift'))
            ->modalHeading(fn (array $arguments): string => $this->formatActionModalHeading(__('cash_shift.close_shift'), $arguments))
            ->modalDescription(__('cash_shift.blind_count_notice'))
            ->modalSubmitActionLabel(__('cash_shift.close_shift'))
            ->icon(Heroicon::OutlinedLockClosed)
            ->color('danger')
            ->authorize('manage_own_cash_shift')
            ->schema([
                TextInput::make('actual_cash')
                    ->label(__('cash_shift.actual_cash'))
                    ->helperText(__('cash_shift.helpers.header_actual_cash'))
                    ->prefix($this->currencySymbol.' ')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(999999999.99)
                    ->rules(['decimal:0,2'])
                    ->required(),

                Textarea::make('notes')
                    ->label(__('cash_shift.notes'))
                    ->helperText(__('cash_shift.helpers.header_closing_notes'))
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->action(function (array $data, array $arguments): void {
                $user = $this->authenticatedUser();
                if (! $user) {
                    return;
                }

                $shiftId = filled($arguments['shift_id'] ?? null) ? (int) $arguments['shift_id'] : null;
                $shift = null;

                try {
                    $shiftId = $this->resolveActionShiftId($arguments, __('cash_shift.close_shift_failed'));

                    $shift = CashShift::query()
                        ->forUser((int) $user->id)
                        ->open()
                        ->whereKey($shiftId)
                        ->first();

                    if (! $shift) {
                        throw CashShiftException::shiftAlreadyClosed();
                    }

                    $notes = filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null;

                    $closedShift = CashShiftService::make()->closeShift(
                        shift: $shift,
                        closedByUserId: (int) $user->id,
                        actualCash: (float) $data['actual_cash'],
                        notes: $notes,
                    );

                    unset($this->openShifts, $this->canOpenAnotherStoreShift);
                    $this->dispatch('cash-shift-updated');

                    if ($user->can('view_cash_shift')) {
                        $symbol = $this->currencySymbol;

                        Notification::make()
                            ->success()
                            ->title(__('cash_shift.shift_closed_success'))
                            ->body(__('cash_shift.close_summary_notification_body', [
                                'expected' => $symbol.' '.number_format((float) $closedShift->expected_cash, 2),
                                'actual' => $symbol.' '.number_format((float) $closedShift->actual_cash, 2),
                                'variance' => $symbol.' '.number_format((float) $closedShift->variance, 2),
                            ]))
                            ->actions([
                                Action::make('view_summary')
                                    ->label(__('cash_shift.view_shift_summary'))
                                    ->url(CashShiftResource::getUrl('view', ['record' => $closedShift])),
                            ])
                            ->send();
                    } else {
                        Notification::make()
                            ->success()
                            ->title(__('cash_shift.count_submitted_blind_title'))
                            ->body(__('cash_shift.count_submitted_blind_body'))
                            ->send();
                    }
                } catch (BusinessLogicException $e) {
                    Log::warning('Header Close Cash Shift Conflict', [
                        'company_id' => $user->company_id,
                        'store_id' => $shift?->store_id,
                        'shift_id' => $shiftId,
                        'user_id' => $user->id,
                        'exception' => $e::class,
                        'message' => $e->getMessage(),
                    ]);

                    Notification::make()
                        ->danger()
                        ->title(__('cash_shift.close_shift_failed'))
                        ->body($e->getMessage())
                        ->send();

                    throw (new Halt)->rollBackDatabaseTransaction(true);
                } catch (Throwable $e) {
                    Log::error('Header Close Cash Shift Failed', [
                        'company_id' => $user->company_id,
                        'store_id' => $shift?->store_id,
                        'shift_id' => $shiftId,
                        'user_id' => $user->id,
                        'exception' => $e::class,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ]);

                    report($e);

                    Notification::make()
                        ->danger()
                        ->title(__('cash_shift.close_shift_failed'))
                        ->body(__('pos.unexpected_error'))
                        ->send();

                    throw (new Halt)->rollBackDatabaseTransaction(true);
                }
            });
    }

    /**
     * Resolve the target open shift for a header action from explicit arguments,
     * only falling back implicitly when the user has exactly one open shift.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function resolveTargetShift(array $arguments): ?CashShift
    {
        if (filled($arguments['shift_id'] ?? null)) {
            return $this->openShifts->firstWhere('id', (int) $arguments['shift_id']);
        }

        if ($this->openShifts->count() === 1) {
            return $this->openShifts->first();
        }

        return null;
    }

    /**
     * Resolve the target shift ID for a header action mutation, rejecting ambiguous calls
     * when the user has multiple open shifts across stores.
     *
     * @param  array<string, mixed>  $arguments
     *
     * @throws CashShiftException
     */
    private function resolveActionShiftId(array $arguments, string $errorTitle): int
    {
        if (filled($arguments['shift_id'] ?? null)) {
            return (int) $arguments['shift_id'];
        }

        if ($this->openShifts->count() === 1) {
            return (int) $this->openShifts->first()->id;
        }

        if ($this->openShifts->count() > 1) {
            throw CashShiftException::shiftNotFound($errorTitle);
        }

        return 0;
    }

    /**
     * Build a modal heading identifying the target store and shift ID when resolvable.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function formatActionModalHeading(string $baseHeading, array $arguments): string
    {
        $shift = $this->resolveTargetShift($arguments);

        if (! $shift) {
            return $baseHeading;
        }

        $storeName = $shift->store?->name;

        return filled($storeName)
            ? "{$baseHeading} — {$storeName} (#{$shift->id})"
            : "{$baseHeading} — #{$shift->id}";
    }

    private function authenticatedUser(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    private function selectedStoreSessionKey(User $user): string
    {
        return 'pos_active_store_id_'.$user->company_id.'_'.$user->id;
    }

    /**
     * @param  array<int, int|string>  $availableStoreIds
     */
    private function resolveDefaultStoreId(User $user, array $availableStoreIds): ?int
    {
        $normalizedIds = array_map('intval', $availableStoreIds);
        $persisted = (int) session($this->selectedStoreSessionKey($user), 0);

        if ($persisted > 0 && in_array($persisted, $normalizedIds, true)) {
            return $persisted;
        }

        return count($normalizedIds) === 1 ? $normalizedIds[0] : null;
    }

    public function render(): View
    {
        return view('livewire.header-cash-shift-switcher');
    }
}
