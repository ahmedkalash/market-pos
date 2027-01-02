<?php

namespace App\Filament\Resources\Vendors\Tables;

use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Actions\SafeDeleteBulkAction;
use App\Filament\Tables\Columns\SafeActiveToggleColumn;
use App\Models\User;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class VendorsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('vendor.name'))
                    ->searchable()
                    ->sortable()
                    ->icon('heroicon-o-building-office')
                    ->iconColor('primary')
                    ->copyable()
                    ->tooltip(__('app.click_to_copy_item')),
                TextColumn::make('tax_number')
                    ->label(__('vendor.tax_number'))
                    ->searchable()
                    ->toggleable()
                    ->copyable()
                    ->tooltip(__('app.click_to_copy_item')),
                TextColumn::make('email')
                    ->label(__('vendor.email'))
                    ->searchable()
                    ->toggleable()
                    ->copyable()
                    ->tooltip(__('app.click_to_copy_item')),
                TextColumn::make('phone')
                    ->label(__('vendor.phone'))
                    ->searchable()
                    ->toggleable()
                    ->copyable()
                    ->tooltip(__('app.click_to_copy_item')),
                TextColumn::make('address')
                    ->label(__('vendor.address'))
                    ->searchable()
                    ->toggleable()
                    ->limit(50)
                    ->wrap()
                    ->copyable()
                    ->tooltip(__('app.click_to_copy_item')),
                SafeActiveToggleColumn::make()
                    ->label(__('vendor.is_active'))
                    ->permission('update_vendor'),
                TextColumn::make('created_at')
                    ->label(__('app.created_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label(__('vendor.is_active'))
                    ->trueLabel(__('vendor.filter_active'))
                    ->falseLabel(__('vendor.filter_inactive'))
                    ->placeholder(__('vendor.filter_all')),

                SelectFilter::make('has_contact_info')
                    ->label(__('vendor.filter_has_contact'))
                    ->placeholder(__('vendor.filter_all'))
                    ->options([
                        'yes' => __('vendor.filter_has_contact_yes'),
                        'no' => __('vendor.filter_has_contact_no'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['value'] ?? null)) {
                            return $query;
                        }

                        if ($data['value'] === 'yes') {
                            return $query->where(
                                fn (Builder $q) => $q->whereNotNull('email')->orWhereNotNull('phone')
                            );
                        }

                        return $query->whereNull('email')->whereNull('phone');
                    }),
            ])
            ->recordActionsColumnLabel(__('app.actions'))
            ->recordActions([
                ActionGroup::make([
                    EditAction::make()
                        ->modalWidth(Width::FiveExtraLarge)
                        ->mutateDataUsing(static function (array $data): array {
                            /** @var User|null $user */
                            $user = Auth::user();
                            if ($user?->isStoreLevel()) {
                                unset($data['is_active']);
                            }

                            return $data;
                        }),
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
