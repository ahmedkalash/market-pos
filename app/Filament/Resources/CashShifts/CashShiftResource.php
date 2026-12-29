<?php

namespace App\Filament\Resources\CashShifts;

use App\Enums\CashShiftStatus;
use App\Filament\Resources\CashShifts\Pages\ListCashShifts;
use App\Filament\Resources\CashShifts\Pages\ViewCashShift;
use App\Filament\Resources\CashShifts\RelationManagers\CashMovementsRelationManager;
use App\Filament\Resources\CashShifts\RelationManagers\SaleInvoicesRelationManager;
use App\Filament\Resources\CashShifts\RelationManagers\SaleReturnInvoicesRelationManager;
use App\Filament\Resources\CashShifts\Schemas\CashShiftInfolist;
use App\Filament\Resources\CashShifts\Tables\CashShiftsTable;
use App\Models\CashShift;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class CashShiftResource extends Resource
{
    protected static ?string $model = CashShift::class;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return __('pos.register');
    }

    public static function getNavigationLabel(): string
    {
        return __('cash_shift.navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('cash_shift.cash_shift');
    }

    public static function getPluralModelLabel(): string
    {
        return __('cash_shift.cash_shifts');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = static::getModel()::query()
            ->where('status', CashShiftStatus::Open)
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'success';
    }

    public static function canViewAny(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('view_any_cash_shift') ?? false;
    }

    public static function canView(Model $record): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('view_cash_shift') ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return CashShiftInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CashShiftsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            CashMovementsRelationManager::class,
            SaleInvoicesRelationManager::class,
            SaleReturnInvoicesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCashShifts::route('/'),
            'view' => ViewCashShift::route('/{record}'),
        ];
    }
}
