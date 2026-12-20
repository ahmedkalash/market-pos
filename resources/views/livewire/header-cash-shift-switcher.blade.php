<div style="display: flex; align-items: center; margin-inline-start: 0.75rem;">
    @php
        /** @var \App\Models\User|null $authUser */
        $authUser = auth()->user();
        $canManageShift = $authUser && $authUser->can('manage_own_cash_shift');
    @endphp

    @if ($canManageShift)
        @php
            $openShifts = $this->openShifts;
            $isCompanyLevel = $authUser->isCompanyLevel();
            $currencySymbol = $this->currencySymbol;
        @endphp

        <style>
            .fi-cash-shift-pill-btn {
                border-radius: 9999px !important;
                white-space: nowrap;
            }
            .fi-cash-shift-label {
                display: inline-flex;
                align-items: center;
                gap: 0.45rem;
            }
            .fi-cash-shift-dot {
                position: relative;
                display: inline-block;
                width: 0.5rem;
                height: 0.5rem;
                border-radius: 9999px;
                background-color: #10b981;
                flex-shrink: 0;
            }
            .fi-cash-shift-dot::after {
                content: '';
                position: absolute;
                inset: 0;
                border-radius: 9999px;
                background-color: #34d399;
                animation: fi-cash-shift-pulse 1.8s cubic-bezier(0, 0, 0.2, 1) infinite;
            }
            @keyframes fi-cash-shift-pulse {
                0% { transform: scale(1); opacity: 0.75; }
                75%, 100% { transform: scale(2.2); opacity: 0; }
            }
        </style>

        @if ($openShifts->isEmpty())
            <x-filament::button
                tag="button"
                type="button"
                color="warning"
                outlined
                size="sm"
                icon="heroicon-m-lock-closed"
                wire:click="mountAction('openShift')"
                class="fi-cash-shift-pill-btn"
            >
                {{ __('cash_shift.shift_closed') }}
            </x-filament::button>
        @else
            <x-filament::dropdown placement="bottom-start" width="sm" teleport>
                <x-slot name="trigger">
                    <x-filament::button
                        tag="button"
                        type="button"
                        color="success"
                        outlined
                        size="sm"
                        icon="heroicon-m-chevron-down"
                        icon-position="after"
                        class="fi-cash-shift-pill-btn"
                    >
                        <span class="fi-cash-shift-label">
                            <span class="fi-cash-shift-dot" aria-hidden="true"></span>
                            @if ($openShifts->count() === 1)
                                @php
                                    $singleShift = $openShifts->first();
                                @endphp
                                <span>
                                    {{ __('cash_shift.shift_open') }}
                                    &middot;
                                    @if ($isCompanyLevel)
                                        {{ $singleShift->store?->name }}
                                    @else
                                        <span dir="ltr">{{ $singleShift->opened_at?->format('h:i A') }}</span>
                                    @endif
                                </span>
                            @else
                                <span>{{ __('cash_shift.open_shifts_count', ['count' => $openShifts->count()]) }}</span>
                            @endif
                        </span>
                    </x-filament::button>
                </x-slot>

                @foreach ($openShifts as $shift)
                    <x-filament::dropdown.header icon="heroicon-o-banknotes" color="success">
                        <div style="display: flex; flex-direction: column; gap: 0.15rem;">
                            <div style="display: flex; align-items: center; justify-content: space-between; gap: 0.5rem;">
                                <span>
                                    @if ($isCompanyLevel)
                                        {{ $shift->store?->name }}
                                    @else
                                        {{ __('cash_shift.shift_id') }}{{ $shift->id }}
                                    @endif
                                </span>
                                <span dir="ltr" style="font-size: 0.7rem; opacity: 0.85;">
                                    {{ $shift->opened_at?->format('h:i A') }}
                                </span>
                            </div>
                            <span style="font-size: 0.7rem; font-weight: 500; opacity: 0.75;">
                                {{ __('cash_shift.opening_float') }}: {{ $currencySymbol }} {{ number_format((float) $shift->opening_float, 2) }}
                            </span>
                        </div>
                    </x-filament::dropdown.header>

                    <x-filament::dropdown.list>
                        <x-filament::dropdown.list.item
                            icon="heroicon-o-arrows-right-left"
                            color="primary"
                            wire:click="mountAction('recordMovement', { shift_id: {{ $shift->id }} })"
                            x-on:click="close()"
                        >
                            {{ __('cash_shift.record_movement') }}
                        </x-filament::dropdown.list.item>

                        <x-filament::dropdown.list.item
                            icon="heroicon-o-lock-closed"
                            color="danger"
                            wire:click="mountAction('closeShift', { shift_id: {{ $shift->id }} })"
                            x-on:click="close()"
                        >
                            {{ __('cash_shift.close_shift') }}
                        </x-filament::dropdown.list.item>
                    </x-filament::dropdown.list>
                @endforeach

                @if ($this->canOpenAnotherStoreShift)
                    <x-filament::dropdown.list>
                        <x-filament::dropdown.list.item
                            icon="heroicon-o-play-circle"
                            color="success"
                            wire:click="mountAction('openShift')"
                            x-on:click="close()"
                        >
                            {{ __('cash_shift.open_another_shift') }}
                        </x-filament::dropdown.list.item>
                    </x-filament::dropdown.list>
                @endif
            </x-filament::dropdown>
        @endif

        <x-filament-actions::modals />
    @endif
</div>
