<?php

namespace App\Filament\Resources\CashShifts\Schemas;

use App\Filament\Resources\CashShifts\Tables\CashShiftsTable;
use App\Models\CashShift;
use App\Models\User;
use Carbon\CarbonInterface;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\TextSize;
use Illuminate\Support\Facades\Auth;

class CashShiftInfolist
{
    public static function configure(Schema $schema): Schema
    {
        /** @var User $authUser */
        $authUser = Auth::user()->loadMissing('company');
        $currencySymbol = $authUser->company?->currency_symbol ?? '$';

        return $schema
            ->components([
                Section::make(__('cash_shift.shift_details'))
                    ->icon('heroicon-o-identification')
                    ->schema([
                        TextEntry::make('id')
                            ->label(__('cash_shift.shift_id'))
                            ->formatStateUsing(fn (mixed $state): string => '#'.$state)
                            ->weight('bold'),

                        TextEntry::make(lang_suffix('store.name'))
                            ->label(__('cash_shift.store'))
                            ->visible(fn (): bool => $authUser->isCompanyLevel()),

                        TextEntry::make('user.name')
                            ->label(__('cash_shift.cashier')),

                        TextEntry::make('status')
                            ->label(__('cash_shift.status'))
                            ->badge(),

                        TextEntry::make('closedBy.name')
                            ->label(__('cash_shift.closed_by'))
                            ->placeholder('—'),

                        TextEntry::make('opened_at')
                            ->label(__('cash_shift.opened_at'))
                            ->dateTime('d-m-Y h:i A'),

                        TextEntry::make('closed_at')
                            ->label(__('cash_shift.closed_at'))
                            ->dateTime('d-m-Y h:i A')
                            ->placeholder('—'),

                        TextEntry::make('duration')
                            ->label(__('cash_shift.duration'))
                            ->state(fn (CashShift $record): string => self::formatShiftDuration($record))
                            ->badge()
                            ->color(fn (CashShift $record): string => $record->isOpen() ? 'success' : 'gray'),

                        TextEntry::make('notes')
                            ->label(__('cash_shift.notes'))
                            ->placeholder('—'),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),

                Section::make(__('cash_shift.reconciliation_summary'))
                    ->icon('heroicon-o-scale')
                    ->description(__('cash_shift.reconciliation_description'))
                    ->schema([
                        TextEntry::make('opening_float')
                            ->label(__('cash_shift.opening_float'))
                            ->badge()
                            ->color('info')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix($currencySymbol.' '),

                        TextEntry::make('live_expected_cash')
                            ->label(__('cash_shift.expected_cash'))
                            ->state(fn (CashShift $record): float => $record->expected_cash !== null
                                ? (float) $record->expected_cash
                                : $record->resolvedBreakdown()['expected_cash'])
                            ->badge()
                            ->color('info')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix($currencySymbol.' ')
                            ->belowContent(Text::make(__('cash_shift.helpers.expected_cash'))->size(TextSize::ExtraSmall)),

                        TextEntry::make('actual_cash')
                            ->label(__('cash_shift.actual_cash'))
                            ->badge()
                            ->color('info')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix($currencySymbol.' ')
                            ->placeholder('—')
                            ->belowContent(Text::make(__('cash_shift.helpers.actual_cash'))->size(TextSize::ExtraSmall)),

                        TextEntry::make('variance')
                            ->label(__('cash_shift.variance'))
                            ->badge()
                            ->color(fn (mixed $state): string => CashShiftsTable::resolveVarianceColor($state))
                            ->formatStateUsing(fn (mixed $state): ?string => CashShiftsTable::formatVarianceBadge($state, $currencySymbol))
                            ->placeholder('—')
                            ->belowContent(
                                Text::make(fn (CashShift $record): string => self::resolveVarianceVerdict($record, $currencySymbol))
                                    ->color(fn (CashShift $record): string => CashShiftsTable::resolveVarianceColor($record->variance))
                                    ->size(TextSize::ExtraSmall)
                            ),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),

                Section::make(__('cash_shift.movements_breakdown'))
                    ->icon('heroicon-o-arrows-right-left')
                    ->description(__('cash_shift.movements_breakdown_description'))
                    ->schema([
                        TextEntry::make('cash_in_total')
                            ->label(__('cash_shift.type_cash_in'))
                            ->state(fn (CashShift $record): float => $record->resolvedBreakdown()['cash_in'])
                            ->badge()
                            ->color('success')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix('+ '.$currencySymbol.' '),

                        TextEntry::make('cash_drop_total')
                            ->label(__('cash_shift.type_cash_drop'))
                            ->state(fn (CashShift $record): float => $record->resolvedBreakdown()['cash_drop'])
                            ->badge()
                            ->color('danger')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix('- '.$currencySymbol.' '),

                        TextEntry::make('petty_cash_out_total')
                            ->label(__('cash_shift.type_petty_cash_out'))
                            ->state(fn (CashShift $record): float => $record->resolvedBreakdown()['petty_cash_out'])
                            ->badge()
                            ->color('danger')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix('- '.$currencySymbol.' '),

                        TextEntry::make('cash_refund_total')
                            ->label(__('cash_shift.type_cash_refund'))
                            ->state(fn (CashShift $record): float => $record->resolvedBreakdown()['cash_refund'])
                            ->badge()
                            ->color('danger')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix('- '.$currencySymbol.' '),

                        TextEntry::make('net_cash_movements')
                            ->label(__('cash_shift.net_cash_movements'))
                            ->state(fn (CashShift $record): float => $record->resolvedBreakdown()['net_cash_movements'])
                            ->badge()
                            ->color(function (mixed $state): string {
                                $val = round((float) $state, 2);

                                return match (true) {
                                    $val > 0 => 'success',
                                    $val < 0 => 'danger',
                                    default => 'info',
                                };
                            })
                            ->formatStateUsing(function (mixed $state) use ($currencySymbol): string {
                                $val = round((float) $state, 2);
                                $formatted = number_format(abs($val), 2, '.', ',');

                                return match (true) {
                                    $val > 0 => "+ {$currencySymbol} {$formatted}",
                                    $val < 0 => "- {$currencySymbol} {$formatted}",
                                    default => "{$currencySymbol} 0.00",
                                };
                            })
                            ->belowContent(Text::make(__('cash_shift.helpers.net_cash_movements'))->size(TextSize::ExtraSmall)),
                    ])
                    ->columns(5)
                    ->columnSpanFull(),

                Section::make(__('cash_shift.payment_breakdown'))
                    ->icon('heroicon-o-banknotes')
                    ->description(__('cash_shift.payment_breakdown_description'))
                    ->schema([
                        TextEntry::make('cash_sales')
                            ->label(__('cash_shift.cash_sales'))
                            ->state(fn (CashShift $record): float => $record->resolvedBreakdown()['cash_sales'])
                            ->badge()
                            ->color('success')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix($currencySymbol.' '),

                        TextEntry::make('card_sales')
                            ->label(__('cash_shift.card_sales'))
                            ->state(fn (CashShift $record): float => $record->resolvedBreakdown()['card_sales'])
                            ->badge()
                            ->color('info')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix($currencySymbol.' '),

                        TextEntry::make('mobile_wallet_sales')
                            ->label(__('cash_shift.mobile_wallet_sales'))
                            ->state(fn (CashShift $record): float => $record->resolvedBreakdown()['mobile_wallet_sales'])
                            ->badge()
                            ->color('info')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix($currencySymbol.' '),

                        TextEntry::make('instapay_sales')
                            ->label(__('cash_shift.instapay_sales'))
                            ->state(fn (CashShift $record): float => $record->resolvedBreakdown()['instapay_sales'])
                            ->badge()
                            ->color('info')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix($currencySymbol.' '),

                        TextEntry::make('total_sales')
                            ->label(__('cash_shift.total_sales'))
                            ->state(fn (CashShift $record): float => $record->resolvedBreakdown()['total_sales'])
                            ->badge()
                            ->color('success')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix($currencySymbol.' '),

                        TextEntry::make('invoices_count')
                            ->label(__('cash_shift.invoices_count'))
                            ->state(fn (CashShift $record): int => $record->resolvedBreakdown()['invoices_count'])
                            ->badge()
                            ->color('info')
                            ->belowContent(Text::make(__('cash_shift.helpers.invoices_count'))->size(TextSize::ExtraSmall)),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),

                Section::make(__('cash_shift.returns_breakdown'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->description(__('cash_shift.returns_breakdown_description'))
                    ->schema([
                        TextEntry::make('cash_refund_drawer')
                            ->label(__('cash_shift.cash_refund_drawer'))
                            ->state(fn (CashShift $record): float => $record->resolvedBreakdown()['cash_refund_drawer'])
                            ->badge()
                            ->color('danger')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix('- '.$currencySymbol.' ')
                            ->belowContent(Text::make(__('cash_shift.cash_refund_drawer_helper'))->size(TextSize::ExtraSmall)),

                        TextEntry::make('cash_refund_store_safe')
                            ->label(__('cash_shift.cash_refund_store_safe'))
                            ->state(fn (CashShift $record): float => $record->resolvedBreakdown()['cash_refund_store_safe'])
                            ->badge()
                            ->color('info')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix($currencySymbol.' ')
                            ->belowContent(Text::make(__('cash_shift.cash_refund_store_safe_helper'))->size(TextSize::ExtraSmall)),

                        TextEntry::make('card_refunds')
                            ->label(__('cash_shift.card_refunds'))
                            ->state(fn (CashShift $record): float => $record->resolvedBreakdown()['card_refunds'])
                            ->badge()
                            ->color('info')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix($currencySymbol.' '),

                        TextEntry::make('mobile_wallet_refunds')
                            ->label(__('cash_shift.mobile_wallet_refunds'))
                            ->state(fn (CashShift $record): float => $record->resolvedBreakdown()['mobile_wallet_refunds'])
                            ->badge()
                            ->color('info')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix($currencySymbol.' '),

                        TextEntry::make('instapay_refunds')
                            ->label(__('cash_shift.instapay_refunds'))
                            ->state(fn (CashShift $record): float => $record->resolvedBreakdown()['instapay_refunds'])
                            ->badge()
                            ->color('info')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix($currencySymbol.' '),

                        TextEntry::make('total_refunds')
                            ->label(__('cash_shift.total_refunds'))
                            ->state(fn (CashShift $record): float => $record->resolvedBreakdown()['total_refunds'])
                            ->badge()
                            ->color('danger')
                            ->numeric(decimalPlaces: 2, locale: 'en')
                            ->prefix('- '.$currencySymbol.' '),

                        TextEntry::make('returns_count')
                            ->label(__('cash_shift.returns_count'))
                            ->state(fn (CashShift $record): int => $record->resolvedBreakdown()['returns_count'])
                            ->badge()
                            ->color('info')
                            ->belowContent(Text::make(__('cash_shift.helpers.returns_count'))->size(TextSize::ExtraSmall)),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
            ]);
    }

    protected static function resolveVarianceVerdict(CashShift $record, string $currencySymbol): string
    {
        if ($record->variance === null) {
            return __('cash_shift.variance_verdict_pending');
        }

        $val = round((float) $record->variance, 2);
        $formattedAmount = $currencySymbol.' '.number_format(abs($val), 2, '.', ',');

        return match (true) {
            $val < 0 => __('cash_shift.variance_verdict_short', ['amount' => $formattedAmount]),
            $val > 0 => __('cash_shift.variance_verdict_over', ['amount' => $formattedAmount]),
            default => __('cash_shift.variance_verdict_balanced'),
        };
    }

    protected static function formatShiftDuration(CashShift $record): string
    {
        if (! $record->opened_at) {
            return '—';
        }

        $end = $record->closed_at ?? now();
        $duration = $record->opened_at
            ->copy()
            ->locale(app()->getLocale())
            ->diffForHumans($end, [
                'syntax' => CarbonInterface::DIFF_ABSOLUTE,
                'parts' => 2,
            ]);

        return $record->isOpen()
            ? __('cash_shift.duration_open', ['duration' => $duration])
            : $duration;
    }
}
