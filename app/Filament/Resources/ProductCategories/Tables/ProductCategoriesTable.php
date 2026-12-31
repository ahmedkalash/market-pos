<?php

namespace App\Filament\Resources\ProductCategories\Tables;

use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Actions\SafeDeleteBulkAction;
use App\Models\User;
use Auth;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class ProductCategoriesTable
{
    public static function configure(Table $table): Table
    {
        /** @var User $user */
        $user = Auth::user();

        return $table
            ->recordActionsColumnLabel(__('app.actions'))
            ->columns([
                SpatieMediaLibraryImageColumn::make('image')
                    ->label(__('app.image'))
                    ->collection('image')
                    ->conversion('thumb')
                    ->circular(),
                TextColumn::make(lang_suffix('store.name'))
                    ->label(__('app.store'))
                    ->sortable()
                    ->badge()
                    ->color('gray')
                    ->searchable(['name_en', 'name_ar'])
                    ->visible(fn () => $user->isCompanyLevel()),
                TextColumn::make('name_en')
                    ->label(__('product_category.name_en'))
                    ->visible(static fn (): bool => is_bilingual_enabled())
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name_ar')
                    ->label(static fn (): string => is_bilingual_enabled() ? __('product_category.name_ar') : __('app.name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make(lang_suffix('parent.name'))
                    ->label(__('product_category.parent_category'))
                    ->default(__('product_category.no_parent_category'))
                    ->color(fn ($record) => $record->parent_id ? 'primary' : 'danger')
                    ->badge()
                    ->searchable(['name_en', 'name_ar'])
                    ->sortable(),
                ToggleColumn::make('is_active')
                    ->label(__('product_category.active'))
                    ->disabled(fn (): bool => ! (Auth::user()?->can('update_product_category') ?? false)),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('store_id')
                    ->label(__('app.store'))
                    ->relationship('store', lang_suffix('name'))
                    ->searchable(['name_en', 'name_ar'])
                    ->visible(fn () => $user->isCompanyLevel())
                    ->preload(),

                TernaryFilter::make('is_active')
                    ->label(__('product_category.active_status')),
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
}
