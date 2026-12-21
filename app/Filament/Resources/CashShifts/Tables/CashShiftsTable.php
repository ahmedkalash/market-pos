<?php

namespace App\Filament\Resources\CashShifts\Tables;

use App\Enums\CashShiftStatus;
use App\Exceptions\BusinessLogicException;
use App\Models\CashShift;
use App\Models\User;
use App\Services\CashShiftService;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Component;
use Throwable;

class CashShiftsTable
{
    public static function configure(Table $table): Table
    {
        /** @var User $user */
        $user = Auth::user()->load('company');
        $currencySymbol = $user->company?->currency_symbol ?? '$';

        return $table
            ->description(__('cash_shift.table_description'))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['store', 'user', 'closedBy']))
            ->columns([
                TextColumn::make('id')
                    ->label(__('cash_shift.shift_id'))
                    ->formatStateUsing(fn (mixed $state): string => '#'.$state)
                    ->weight('bold')
                    ->sortable(),

                TextColumn::make(lang_suffix('store.name'))
                    ->label(__('cash_shift.store'))
                    ->visible(fn (): bool => $user->isCompanyLevel())
                    ->searchable(['name_en', 'name_ar'])
                    ->toggleable(),

                TextColumn::make('user.name')
                    ->label(__('cash_shift.cashier'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('status')
                    ->label(__('cash_shift.status'))
                    ->badge(),

                TextColumn::make('opening_float')
                    ->label(__('cash_shift.opening_float'))
                    ->badge()
                    ->color('info')
                    ->numeric(decimalPlaces: 2, locale: 'en')
                    ->prefix($currencySymbol.' ')
                    ->sortable(),

                TextColumn::make('expected_cash')
                    ->label(__('cash_shift.expected_cash'))
                    ->badge()
                    ->color('info')
                    ->numeric(decimalPlaces: 2, locale: 'en')
                    ->prefix($currencySymbol.' ')
                    ->tooltip(__('cash_shift.helpers.expected_cash'))
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('actual_cash')
                    ->label(__('cash_shift.actual_cash'))
                    ->badge()
                    ->color('info')
                    ->numeric(decimalPlaces: 2, locale: 'en')
                    ->prefix($currencySymbol.' ')
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('variance')
                    ->label(__('cash_shift.variance'))
                    ->badge()
                    ->color(fn (mixed $state): string => self::resolveVarianceColor($state))
                    ->formatStateUsing(fn (mixed $state): ?string => self::formatVarianceBadge($state, $currencySymbol))
                    ->tooltip(__('cash_shift.helpers.variance'))
                    ->placeholder('—')
                    ->sortable()
                    ->summarize(
                        Sum::make('sum')
                            ->label(__('cash_shift.net_variance_total'))
                            ->formatStateUsing(fn (mixed $state): string => self::formatNetVarianceTotal($state, $currencySymbol))
                    ),

                TextColumn::make('opened_at')
                    ->label(__('cash_shift.opened_at'))
                    ->dateTime('d-m-Y h:i A')
                    ->sortable(),

                TextColumn::make('closed_at')
                    ->label(__('cash_shift.closed_at'))
                    ->dateTime('d-m-Y h:i A')
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('closedBy.name')
                    ->label(__('cash_shift.closed_by'))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('store_id')
                    ->label(__('cash_shift.store'))
                    ->relationship('store', lang_suffix('name'))
                    ->multiple()
                    ->searchable(['name_en', 'name_ar'])
                    ->preload()
                    ->visible(fn (): bool => $user->isCompanyLevel())
                    ->native(false),

                SelectFilter::make('user_id')
                    ->label(__('cash_shift.cashier'))
                    ->relationship('user', 'name')
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->native(false),

                SelectFilter::make('status')
                    ->label(__('cash_shift.status'))
                    ->options(CashShiftStatus::class)
                    ->native(false),

                Filter::make('variance_state')
                    ->schema([
                        Select::make('state')
                            ->label(__('cash_shift.variance_filter'))
                            ->helperText(__('cash_shift.helpers.variance_filter'))
                            ->options([
                                'short' => __('cash_shift.variance_short_only'),
                                'over' => __('cash_shift.variance_over_only'),
                                'balanced' => __('cash_shift.variance_balanced_only'),
                                'non_zero' => __('cash_shift.variance_non_zero'),
                            ])
                            ->placeholder(__('cash_shift.variance_all'))
                            ->native(false),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['state'] ?? null) {
                            'short' => $query->whereNotNull('variance')->where('variance', '<', 0),
                            'over' => $query->whereNotNull('variance')->where('variance', '>', 0),
                            'balanced' => $query->whereNotNull('variance')->where('variance', '=', 0),
                            'non_zero' => $query->whereNotNull('variance')->where('variance', '!=', 0),
                            default => $query,
                        };
                    })
                    ->indicateUsing(function (array $data): array {
                        $state = $data['state'] ?? null;
                        if (! $state) {
                            return [];
                        }

                        $label = match ($state) {
                            'short' => __('cash_shift.variance_short_only'),
                            'over' => __('cash_shift.variance_over_only'),
                            'balanced' => __('cash_shift.variance_balanced_only'),
                            'non_zero' => __('cash_shift.variance_non_zero'),
                            default => $state,
                        };

                        return [
                            Indicator::make(__('cash_shift.variance_filter').': '.$label)
                                ->removeField('state'),
                        ];
                    }),

                Filter::make('opened_at')
                    ->columnSpan(2)
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                DatePicker::make('opened_from')
                                    ->label(__('cash_shift.opened_from'))
                                    ->helperText(__('cash_shift.helpers.opened_from'))
                                    ->native(false)
                                    ->locale(app()->getLocale())
                                    ->format('Y-m-d')
                                    ->displayFormat('d/m/Y'),
                                DatePicker::make('opened_until')
                                    ->label(__('cash_shift.opened_until'))
                                    ->helperText(__('cash_shift.helpers.opened_until'))
                                    ->native(false)
                                    ->locale(app()->getLocale())
                                    ->format('Y-m-d')
                                    ->displayFormat('d/m/Y'),
                            ]),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['opened_from'] ?? null,
                                fn (Builder $query, string $date): Builder => $query->whereDate('opened_at', '>=', $date),
                            )
                            ->when(
                                $data['opened_until'] ?? null,
                                fn (Builder $query, string $date): Builder => $query->whereDate('opened_at', '<=', $date),
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['opened_from'] ?? null) {
                            $indicators[] = Indicator::make(__('cash_shift.opened_from').': '.Carbon::parse($data['opened_from'])->format('d/m/Y'))
                                ->removeField('opened_from');
                        }
                        if ($data['opened_until'] ?? null) {
                            $indicators[] = Indicator::make(__('cash_shift.opened_until').': '.Carbon::parse($data['opened_until'])->format('d/m/Y'))
                                ->removeField('opened_until');
                        }

                        return $indicators;
                    }),
            ])
            ->filtersLayout(FiltersLayout::Modal)
            ->filtersFormColumns(4)
            ->recordActionsColumnLabel(__('app.actions'))
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make()
                        ->authorize('view_cash_shift'),
                    self::makeForceCloseAction(),
                ]),
            ])
            ->toolbarActions([])
            ->defaultSort('opened_at', 'desc');
    }

    /**
     * Resolve Filament semantic color for a cash variance amount.
     */
    public static function resolveVarianceColor(mixed $state): string
    {
        if ($state === null || $state === '') {
            return 'gray';
        }

        $val = round((float) $state, 2);

        return match (true) {
            $val < 0 => 'danger',
            $val > 0 => 'warning',
            default => 'success',
        };
    }

    /**
     * Format a cash variance badge label with explicit sign and status tag (Short / Over / Balanced).
     */
    public static function formatVarianceBadge(mixed $state, string $currencySymbol): ?string
    {
        if ($state === null || $state === '') {
            return null;
        }

        $val = round((float) $state, 2);
        $formattedAmount = number_format(abs($val), 2, '.', ',');

        return match (true) {
            $val < 0 => "- {$currencySymbol} {$formattedAmount} — ".__('cash_shift.variance_short'),
            $val > 0 => "+ {$currencySymbol} {$formattedAmount} — ".__('cash_shift.variance_over'),
            default => "{$currencySymbol} 0.00 — ".__('cash_shift.variance_balanced'),
        };
    }

    /**
     * Format the table's net variance sum without per-shift status labels (Balanced/Short/Over),
     * since offsetting discrepancies can sum to zero.
     */
    public static function formatNetVarianceTotal(mixed $state, string $currencySymbol): string
    {
        if ($state === null || $state === '') {
            return '—';
        }

        $val = round((float) $state, 2);
        $formattedAmount = number_format(abs($val), 2, '.', ',');

        return match (true) {
            $val < 0 => "- {$currencySymbol} {$formattedAmount}",
            $val > 0 => "+ {$currencySymbol} {$formattedAmount}",
            default => "{$currencySymbol} 0.00",
        };
    }

    /**
     * Reusable Manager Force-Close action shared between the shifts table and detail view.
     */
    public static function makeForceCloseAction(?Closure $afterClose = null): Action
    {
        /** @var User|null $user */
        $user = Auth::user()?->loadMissing('company');
        $currencySymbol = $user?->company?->currency_symbol ?? '$';

        return Action::make('force_close')
            ->label(__('cash_shift.force_close_shift'))
            ->icon('heroicon-o-lock-closed')
            ->color('danger')
            ->modalHeading(__('cash_shift.force_close_confirm_title'))
            ->modalDescription(__('cash_shift.force_close_confirm_desc'))
            ->modalSubmitActionLabel(__('cash_shift.force_close_shift'))
            ->authorize('force_close_cash_shift')
            ->visible(fn (CashShift $record): bool => $record->isOpen())
            ->schema([
                TextInput::make('expected_cash_preview')
                    ->label(__('cash_shift.expected_cash'))
                    ->prefix($currencySymbol.' ')
                    ->disabled()
                    ->dehydrated(false)
                    ->default(fn (CashShift $record): string => number_format($record->resolvedBreakdown()['expected_cash'], 2, '.', ''))
                    ->helperText(__('cash_shift.helpers.expected_cash_force_close')),

                TextInput::make('actual_cash')
                    ->label(__('cash_shift.actual_cash'))
                    ->prefix($currencySymbol.' ')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(999999999.99)
                    ->rules(['decimal:0,2'])
                    ->required()
                    ->helperText(__('cash_shift.helpers.actual_cash_force_close')),

                Textarea::make('notes')
                    ->label(__('cash_shift.notes'))
                    ->rows(3)
                    ->maxLength(1000)
                    ->helperText(__('cash_shift.helpers.force_close_notes')),
            ])
            ->action(function (CashShift $record, array $data, Component $livewire) use ($afterClose): void {
                try {
                    CashShiftService::make()->closeShift(
                        shift: $record,
                        closedByUserId: (int) Auth::id(),
                        actualCash: (float) $data['actual_cash'],
                        notes: $data['notes'] ?? null,
                    );

                    Notification::make()
                        ->success()
                        ->title(__('cash_shift.shift_closed_success'))
                        ->send();

                    $livewire->dispatch('cash-shift-updated');

                    if ($afterClose) {
                        $afterClose($record);
                    }
                } catch (BusinessLogicException $e) {
                    Log::warning('Force Close Cash Shift Conflict', [
                        'company_id' => $record->company_id,
                        'store_id' => $record->store_id,
                        'shift_id' => $record->id,
                        'closed_by' => Auth::id(),
                        'exception' => $e::class,
                        'message' => $e->getMessage(),
                    ]);

                    Notification::make()
                        ->danger()
                        ->title(__('cash_shift.force_close_failed'))
                        ->body($e->getMessage())
                        ->send();

                    throw (new Halt)->rollBackDatabaseTransaction(true);
                } catch (Throwable $e) {
                    Log::error('Force Close Cash Shift Failed', [
                        'company_id' => $record->company_id,
                        'store_id' => $record->store_id,
                        'shift_id' => $record->id,
                        'closed_by' => Auth::id(),
                        'exception' => $e::class,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ]);

                    report($e);

                    Notification::make()
                        ->danger()
                        ->title(__('cash_shift.force_close_failed'))
                        ->body(__('pos.unexpected_error'))
                        ->send();

                    throw (new Halt)->rollBackDatabaseTransaction(true);
                }
            });
    }
}
