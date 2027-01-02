<?php

namespace App\Filament\Resources\ShippingDestinations;

use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Actions\SafeDeleteBulkAction;
use App\Filament\Forms\Components\SafeActiveToggle;
use App\Filament\Resources\ShippingDestinations\Pages\ManageShippingDestinations;
use App\Filament\Tables\Columns\SafeActiveToggleColumn;
use App\Models\ShippingDestination;
use App\Models\User;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class ShippingDestinationResource extends Resource
{
    protected static ?string $model = ShippingDestination::class;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedTruck;

    public static function getNavigationGroup(): ?string
    {
        return __('app.settings');
    }

    public static function getModelLabel(): string
    {
        return __('shipping.shipping_destination');
    }

    public static function getPluralModelLabel(): string
    {
        return __('shipping.destinations');
    }

    public static function canViewAny(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('view_any_shipping_destination') ?? false;
    }

    public static function canView(Model $record): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('view_shipping_destination') ?? false;
    }

    public static function canCreate(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('create_shipping_destination') ?? false;
    }

    public static function canEdit(Model $record): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('update_shipping_destination') ?? false;
    }

    public static function canDelete(Model $record): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('delete_shipping_destination') ?? false;
    }

    public static function canDeleteAny(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('delete_any_shipping_destination') ?? false;
    }

    public static function getFormSchema(): array
    {
        /** @var User $user */
        $user = Auth::user();

        return [
            Select::make('store_id')
                ->label(__('app.store'))
                ->relationship('store', lang_suffix('name'), fn (Builder $query, ?Model $record) => $query->active($record?->store_id))
                ->required()
                ->searchable(['name_en', 'name_ar'])
                ->preload()
                ->visible(fn () => $user?->isCompanyLevel())
                ->disabled(fn (string $operation): bool => $operation === 'edit')
                ->dehydrated(fn (string $operation): bool => $operation !== 'edit'),
            Hidden::make('store_id')
                ->default($user->store_id)
                ->visible(fn () => $user?->isStoreLevel())
                ->disabled(fn (string $operation): bool => $operation === 'edit')
                ->dehydrated(fn (string $operation): bool => $operation !== 'edit'),
            TextInput::make('name')
                ->label(__('shipping.destination_name'))
                ->required()
                ->maxLength(255),
            TextInput::make('cost')
                ->label(__('shipping.shipping_cost'))
                ->required()
                ->numeric()
                ->default(0)
                ->minValue(0)
                ->prefix($user->company->currency_symbol ?? 'ج.م'),
            SafeActiveToggle::make()
                ->label(__('shipping.is_active')),
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components(self::getFormSchema());
    }

    public static function table(Table $table): Table
    {
        /** @var User $user */
        $user = Auth::user();

        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with('store'))
            ->recordActionsColumnLabel(__('app.actions'))
            ->columns([
                TextColumn::make(lang_suffix('store.name'))
                    ->label(__('app.store'))
                    ->sortable()
                    ->badge()
                    ->color('gray')
                    ->visible(fn () => $user->isCompanyLevel()),
                TextColumn::make('name')
                    ->label(__('shipping.destination_name'))
                    ->description(static fn (ShippingDestination $record): ?string => ($record->is_active && ! ($record->store?->is_active ?? true)) ? __('deletion.store_closed_badge') : null)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('cost')
                    ->label(__('shipping.shipping_cost'))
                    ->numeric()
                    ->formatStateUsing(fn (?string $state) => $state ? $state.' '.($user->company->currency_symbol ?? 'ج.م') : '—')
                    ->badge()
                    ->color('info')
                    ->sortable(),
                SafeActiveToggleColumn::make()
                    ->label(__('shipping.is_active'))
                    ->permission('update_shipping_destination'),
            ])
            ->filters([
                SelectFilter::make('store_id')
                    ->label(__('app.store'))
                    ->relationship('store', lang_suffix('name'))
                    ->searchable(['name_en', 'name_ar'])
                    ->preload()
                    ->visible(fn () => $user->isCompanyLevel()),
                TernaryFilter::make('is_active')
                    ->label(__('shipping.is_active')),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make()
                        ->visible(static fn (ShippingDestination $record): bool => $record->store?->is_active ?? true),
                    SafeDeleteAction::make(),
                ])->label(__('app.actions')),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    SafeDeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageShippingDestinations::route('/'),
        ];
    }
}
