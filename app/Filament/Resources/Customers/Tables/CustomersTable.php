<?php

namespace App\Filament\Resources\Customers\Tables;

use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Actions\SafeDeleteBulkAction;
use App\Filament\Tables\Columns\SafeActiveToggleColumn;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class CustomersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('customer.name'))
                    ->copyable()
                    ->tooltip(__('app.click_to_copy_item'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('phone')
                    ->label(__('customer.phone'))
                    ->copyable()
                    ->tooltip(__('app.click_to_copy_item'))
                    ->searchable(),
                TextColumn::make('email')
                    ->label(__('customer.email'))
                    ->copyable()
                    ->tooltip(__('app.click_to_copy_item'))
                    ->searchable(),
                TextColumn::make('tax_number')
                    ->label(__('customer.tax_number'))
                    ->copyable()
                    ->tooltip(__('app.click_to_copy_item'))
                    ->searchable(),
                SafeActiveToggleColumn::make()
                    ->label(__('customer.is_active'))
                    ->permission('update_customer'),
                TextColumn::make('created_at')
                    ->label(__('customer.created_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label(__('customer.updated_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label(__('customer.is_active')),
            ])
            ->recordActionsColumnLabel(__('app.actions'))
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                    SafeDeleteAction::make(),
                ])
                    ->label(__('app.actions'))
                    ->tooltip(__('app.actions')),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    SafeDeleteBulkAction::make(),
                ]),
            ]);
    }
}
