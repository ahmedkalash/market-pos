<?php

namespace App\Filament\Resources\Stores\Tables;

use App\Enums\Roles;
use App\Exceptions\DeletionException;
use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Resources\Stores\StoreResource;
use App\Models\Store;
use App\Models\User;
use App\Services\SafeDeletionService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class StoresTable
{
    public static function configure(Table $table): Table
    {
        return $table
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
                    ->state(fn ($record) => $record->users()
                        ->role(Roles::STORE_MANAGER->value)
                        ->pluck('name')
                        ->toArray())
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
                    Action::make('toggleActive')
                        ->label(static fn (Store $record): string => $record->is_active ? __('app.deactivate') : __('app.activate'))
                        ->icon(static fn (Store $record): string => $record->is_active ? 'heroicon-m-x-circle' : 'heroicon-m-check-circle')
                        ->color(static fn (Store $record): string => $record->is_active ? 'danger' : 'success')
                        ->requiresConfirmation()
                        ->visible(static fn (Store $record): bool => StoreResource::canEdit($record) && (Auth::user()?->isCompanyLevel() ?? false))
                        ->action(static function (Store $record): void {
                            $actor = Auth::user();
                            $actor = $actor instanceof User ? $actor : null;

                            try {
                                if ($record->is_active) {
                                    SafeDeletionService::make()->deactivate($record, $actor);
                                } else {
                                    SafeDeletionService::make()->activate($record, $actor);
                                }
                            } catch (DeletionException $e) {
                                Notification::make()
                                    ->danger()
                                    ->title($e->getTitle())
                                    ->body($e->getMessage())
                                    ->send();

                                throw (new Halt)->rollBackDatabaseTransaction(true);
                            }

                            $record->refresh();

                            Notification::make()
                                ->success()
                                ->title($record->is_active ? __('app.activated_successfully') : __('app.deactivated_successfully'))
                                ->send();
                        }),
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
