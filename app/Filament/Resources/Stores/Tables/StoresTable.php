<?php

namespace App\Filament\Resources\Stores\Tables;

use App\Enums\Roles;
use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Actions\SafeToggleActiveAction;
use App\Filament\Resources\Stores\StoreResource;
use App\Models\Store;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class StoresTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with([
                'users' => static fn ($q) => $q->active()->role(Roles::STORE_MANAGER->value),
            ]))
            ->recordActionsColumnLabel(__('app.actions'))
            ->columns([
                SpatieMediaLibraryImageColumn::make('images')
                    ->label(__('app.image'))
                    ->collection('images')
                    ->conversion('thumb')
                    ->circular()
                    ->stacked(),

                TextColumn::make('name_en')
                    ->label(__('app.name_en'))
                    ->visible(static fn (): bool => is_bilingual_enabled())
                    ->searchable()
                    ->sortable(),

                TextColumn::make('name_ar')
                    ->label(static fn (): string => is_bilingual_enabled() ? __('app.name_ar') : __('app.name'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('managers')
                    ->label(__('app.managers'))
                    ->state(static fn (Store $record): array => $record->users->pluck('name')->all())
                    ->badge()
                    ->listWithLineBreaks()
                    ->color('info'),

                TextColumn::make('phone')
                    ->label(__('app.phone'))
                    ->searchable()
                    ->copyable()
                    ->tooltip(__('app.click_to_copy_item')),

                IconColumn::make('is_active')
                    ->label(__('app.active'))
                    ->boolean()
                    ->width('80px'),

                TextColumn::make('created_at')
                    ->label(__('app.created'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label(__('app.active')),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    SafeToggleActiveAction::make()
                        ->visible(static fn (Store $record): bool => StoreResource::canEdit($record) && (Auth::user()?->isCompanyLevel() ?? false))
                        ->authorize(static fn (Store $record): bool => StoreResource::canEdit($record) && (Auth::user()?->isCompanyLevel() ?? false)),
                    SafeDeleteAction::make(),
                ])
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->label(null)
                    ->tooltip(__('app.actions')),
            ])
            ->toolbarActions([
                //
            ])
            ->defaultSort('created_at', 'desc');
    }
}
