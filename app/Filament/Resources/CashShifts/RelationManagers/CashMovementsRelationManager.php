<?php

namespace App\Filament\Resources\CashShifts\RelationManagers;

use App\Enums\CashMovementType;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\User;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;

class CashMovementsRelationManager extends RelationManager
{
    protected static string $relationship = 'movements';

    #[On('cash-shift-updated')]
    public function refreshMovements(): void {}

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('cash_shift.movements');
    }

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        if (! $ownerRecord instanceof CashShift) {
            return null;
        }

        $count = (int) $ownerRecord->resolvedBreakdown()['movements_count'];

        return $count > 0 ? (string) $count : null;
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('view_cash_shift') ?? false;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        /** @var User|null $authUser */
        $authUser = Auth::user()?->loadMissing('company');
        $currencySymbol = $authUser?->company?->currency_symbol ?? '$';

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['user']))
            ->recordTitleAttribute('reason')
            ->emptyStateHeading(__('cash_shift.no_movements_yet'))
            ->defaultSort('created_at', 'desc')
            ->defaultPaginationPageOption(10)
            ->paginated([10, 25, 50])
            ->columns([
                TextColumn::make('type')
                    ->label(__('cash_shift.movement_type'))
                    ->badge()
                    ->sortable(),

                TextColumn::make('amount')
                    ->label(__('cash_shift.amount'))
                    ->badge()
                    ->color(fn (CashMovement $record): string => $record->type === CashMovementType::CashIn ? 'success' : 'danger')
                    ->numeric(decimalPlaces: 2, locale: 'en')
                    ->prefix(fn (CashMovement $record): string => ($record->type->isInflow() ? '+ ' : '- ').$currencySymbol.' ')
                    ->sortable(),

                TextColumn::make('reason')
                    ->label(__('cash_shift.reason'))
                    ->searchable()
                    ->wrap(),

                TextColumn::make('user.name')
                    ->label(__('cash_shift.recorded_by'))
                    ->searchable()
                    ->placeholder('—'),

                TextColumn::make('created_at')
                    ->label(__('cash_shift.recorded_at'))
                    ->dateTime('d-m-Y h:i A')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label(__('cash_shift.movement_type'))
                    ->multiple()
                    ->options(CashMovementType::class)
                    ->native(false),
            ])
            ->headerActions([])
            ->recordActions([])
            ->toolbarActions([]);
    }
}
