<?php

namespace App\Filament\Resources\UnitOfMeasures\Tables;

use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Actions\SafeDeleteBulkAction;
use App\Models\UnitOfMeasure;
use App\Models\User;
use Auth;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class UnitOfMeasuresTable
{
    public static function configure(Table $table): Table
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
                TextColumn::make('name_ar')
                    ->label(static fn (): string => is_bilingual_enabled() ? __('unit_of_measure.name_ar') : __('app.name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name_en')
                    ->label(__('unit_of_measure.name_en'))
                    ->visible(static fn (): bool => is_bilingual_enabled())
                    ->searchable()
                    ->sortable(),
                TextColumn::make('abbreviation_ar')
                    ->label(static fn (): string => is_bilingual_enabled() ? __('unit_of_measure.abbreviation_ar') : __('unit_of_measure.abbreviation'))
                    ->searchable(),
                TextColumn::make('abbreviation_en')
                    ->label(__('unit_of_measure.abbreviation_en'))
                    ->visible(static fn (): bool => is_bilingual_enabled())
                    ->searchable(),
                IconColumn::make('allow_decimals')
                    ->label(__('unit_of_measure.allow_decimals'))
                    ->boolean()
                    ->sortable(),
                TextColumn::make('allowed_decimals')
                    ->label(__('unit_of_measure.allowed_decimals'))
                    ->badge()
                    ->color(static fn ($record): string => $record->allow_decimals ? 'info' : 'gray')
                    ->formatStateUsing(static fn ($state, $record): string => $record->allow_decimals ? (string) $state : '—')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(__('app.created_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('store_id')
                    ->label(__('app.store'))
                    ->relationship('store', lang_suffix('name'))
                    ->searchable(['name_en', 'name_ar'])
                    ->preload()
                    ->visible(fn () => $user->isCompanyLevel()),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make()
                        ->visible(static fn (UnitOfMeasure $record): bool => $record->store?->is_active ?? true),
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
