<?php

namespace App\Filament\Resources\InvoiceExtraItemPresets\Tables;

use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Actions\SafeDeleteBulkAction;
use App\Filament\Tables\Columns\SafeActiveToggleColumn;
use App\Models\InvoiceExtraItemPreset;
use App\Models\User;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class InvoiceExtraItemPresetsTable
{
    public static function configure(Table $table): Table
    {
        /** @var User $user */
        $user = Auth::user()->load('company');

        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with('store'))
            ->columns([
                TextColumn::make(lang_suffix('store.name'))
                    ->label(__('app.store'))
                    ->searchable(['name_en', 'name_ar'])
                    ->sortable()
                    ->hidden($user->isStoreLevel()),
                TextColumn::make('name')
                    ->label(__('app.name'))
                    ->description(static fn (InvoiceExtraItemPreset $record): ?string => ($record->is_active && ! ($record->store?->is_active ?? true)) ? __('deletion.store_closed_badge') : null)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('action_type')
                    ->label(__('extra_item.action_type'))
                    ->badge(),
                TextColumn::make('amount')
                    ->label(__('app.amount'))
                    ->numeric()
                    ->suffix(' '.$user->company->currency_symbol ?? 'ج.م')
                    ->badge()
                    ->color('info')
                    ->sortable(),
                TextColumn::make('invoice_type')
                    ->label(__('extra_item.invoice_type'))
                    ->badge(),
                SafeActiveToggleColumn::make()
                    ->label(__('app.is_active'))
                    ->permission('update_invoice_extra_item_preset'),
                TextColumn::make('created_at')
                    ->label(__('app.created_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label(__('app.updated_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActionsColumnLabel(__('app.actions'))
            ->filters([
                SelectFilter::make('store_id')
                    ->label(__('app.store'))
                    ->relationship('store', lang_suffix('name'))
                    ->searchable(['name_en', 'name_ar'])
                    ->preload()
                    ->visible(fn () => $user->isCompanyLevel()),
                TernaryFilter::make('is_active')
                    ->label(__('app.is_active')),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make()
                        ->visible(static fn (InvoiceExtraItemPreset $record): bool => $record->store?->is_active ?? true),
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
