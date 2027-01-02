<?php

namespace App\Filament\Resources\Brands;

use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Actions\SafeDeleteBulkAction;
use App\Filament\Forms\Components\SafeActiveToggle;
use App\Filament\Resources\Brands\Pages\ManageBrands;
use App\Filament\Tables\Columns\SafeActiveToggleColumn;
use App\Models\Brand;
use App\Models\User;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class BrandResource extends Resource
{
    protected static ?string $model = Brand::class;

    public static function canViewAny(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('view_any_brand') ?? false;
    }

    public static function canCreate(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('create_brand') ?? false;
    }

    public static function canEdit(Model $record): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('update_brand') ?? false;
    }

    public static function canDelete(Model $record): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return ($user?->isCompanyLevel() ?? false) && $user->can('delete_brand');
    }

    public static function canDeleteAny(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return ($user?->isCompanyLevel() ?? false) && $user->can('delete_any_brand');
    }

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function getNavigationGroup(): ?string
    {
        return __('product.catalog');
    }

    protected static ?int $navigationSort = 4;

    public static function getLabel(): ?string
    {
        return __('brand.brand');
    }

    public static function getPluralLabel(): ?string
    {
        return __('brand.brands');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name_ar')
                    ->label(static fn (): string => is_bilingual_enabled() ? __('brand.name_ar') : __('app.name'))
                    ->required()
                    ->maxLength(255),
                TextInput::make('name_en')
                    ->label(__('brand.name_en'))
                    ->visible(static fn (): bool => is_bilingual_enabled())
                    ->required(static fn (): bool => is_bilingual_enabled())
                    ->maxLength(255),
                SafeActiveToggle::make()
                    ->label(__('brand.is_active'))
                    ->helperText(__('brand.is_active_helper')),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordActionsColumnLabel(__('app.actions'))
            ->columns([
                TextColumn::make('name_ar')
                    ->label(static fn (): string => is_bilingual_enabled() ? __('brand.name_ar') : __('app.name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name_en')
                    ->label(__('brand.name_en'))
                    ->visible(static fn (): bool => is_bilingual_enabled())
                    ->searchable()
                    ->sortable(),
                SafeActiveToggleColumn::make()
                    ->label(__('brand.is_active'))
                    ->permission('update_brand'),
                TextColumn::make('created_at')
                    ->label(__('app.created_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label(__('app.updated_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label(__('brand.is_active')),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    SafeDeleteAction::make(),
                ]),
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
            'index' => ManageBrands::route('/'),
        ];
    }
}
