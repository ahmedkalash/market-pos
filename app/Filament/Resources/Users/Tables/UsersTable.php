<?php

namespace App\Filament\Resources\Users\Tables;

use App\Enums\Roles;
use App\Exceptions\DeletionException;
use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Actions\SafeDeleteBulkAction;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Services\SafeDeletionService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Role;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        /** @var User $authUser */
        $authUser = Auth::user();

        return $table
            ->recordUrl(null)
            ->recordActionsColumnLabel(__('app.actions'))
            ->searchPlaceholder(__('app.search_users_placeholder'))
            ->columns([
                SpatieMediaLibraryImageColumn::make('avatar')
                    ->label(__('app.avatar'))
                    ->collection('avatar')
                    ->circular(),

                TextColumn::make('name')
                    ->label(__('app.name'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('email')
                    ->label(__('app.email'))
                    ->searchable()
                    ->icon('heroicon-m-envelope')
                    ->copyable()
                    ->tooltip(__('app.click_to_copy_item')),

                TextColumn::make('roles.name')
                    ->label(__('app.role'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('roles.'.$state)),

                TextColumn::make('store.name')
                    ->label(__('app.store'))
                    ->placeholder(__('app.all_stores'))
                    ->badge()
                    ->color('gray')
                    ->visible($authUser->isSuperAdmin() || $authUser->isCompanyLevel()),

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
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('role')
                    ->label(__('app.role'))
                    ->relationship('roles', 'name', function ($query) use ($authUser) {
                        $query->where('roles.company_id', $authUser->company_id);

                        // 1. Enforce Company Admin Protection
                        if (! $authUser->isCompanyAdmin() && ! $authUser->isSuperAdmin()) {
                            $query->where('name', '!=', Roles::COMPANY_ADMIN->value);
                        }

                        // 2. Enforce Store Manager Protection
                        if ($authUser->isStoreLevel() && ! $authUser->isStoreManager()) {
                            $query->where('name', '!=', Roles::STORE_MANAGER->value);
                        }

                        return $query;
                    })
                    ->getOptionLabelFromRecordUsing(fn (Role $record) => __('roles.'.$record->name))
                    ->multiple()
                    ->preload(),

                SelectFilter::make('store_id')
                    ->label(__('app.store'))
                    ->relationship('store', lang_suffix('name'), fn ($query) => $query->where('company_id', $authUser->company_id))
                    ->searchable(['name_en', 'name_ar'])
                    ->preload()
                    ->visible($authUser->isSuperAdmin() || $authUser->isCompanyLevel()),

                TernaryFilter::make('is_active')
                    ->label(__('app.view_active')),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make()
                        ->visible(static fn (User $record): bool => UserResource::canView($record)),
                    EditAction::make()
                        ->visible(static fn (User $record): bool => UserResource::canEdit($record)),
                    SafeDeleteAction::make()
                        ->visible(static fn (User $record): bool => UserResource::canDelete($record)),
                    Action::make('toggleActive')
                        ->label(static fn (User $record): string => $record->is_active ? __('app.deactivate') : __('app.activate'))
                        ->icon(static fn (User $record): string => $record->is_active ? 'heroicon-m-x-circle' : 'heroicon-m-check-circle')
                        ->color(static fn (User $record): string => $record->is_active ? 'danger' : 'success')
                        ->requiresConfirmation()
                        ->visible(static fn (User $record): bool => UserResource::canEdit($record))
                        ->authorize(static fn (User $record): bool => UserResource::canEdit($record))
                        ->action(static function (User $record): void {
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
                ])
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->label(null)
                    ->tooltip(__('app.actions')),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    SafeDeleteBulkAction::make(),
                    BulkAction::make('activate')
                        ->label(__('app.activate_selected'))
                        ->icon('heroicon-m-check-circle')
                        ->color('success')
                        ->visible(static fn (): bool => Auth::user()?->can('update_user') ?? false)
                        ->authorize('update_user')
                        ->action(static function (Collection $records): void {
                            $actor = Auth::user();
                            $actor = $actor instanceof User ? $actor : null;
                            $service = SafeDeletionService::make();

                            $updatedCount = 0;
                            $skippedNames = [];
                            $lastException = null;

                            foreach ($records as $record) {
                                if (! $record instanceof User) {
                                    continue;
                                }

                                try {
                                    $service->activate($record, $actor);
                                    $updatedCount++;
                                } catch (DeletionException $e) {
                                    $skippedNames[] = $record->name;
                                    $lastException = $e;
                                }
                            }

                            $separator = app()->getLocale() === 'ar' ? '، ' : ', ';

                            if ($updatedCount === 0 && empty($skippedNames)) {
                                return;
                            }

                            if ($updatedCount === 0) {
                                Notification::make()
                                    ->danger()
                                    ->title(__('deletion.bulk_none_updated_title'))
                                    ->body(count($skippedNames) === 1 && $lastException !== null
                                        ? $lastException->getMessage()
                                        : __('deletion.bulk_none_updated_body', ['records' => implode($separator, $skippedNames)]))
                                    ->send();

                                throw (new Halt)->rollBackDatabaseTransaction(true);
                            }

                            if (! empty($skippedNames)) {
                                Notification::make()
                                    ->warning()
                                    ->title(__('deletion.bulk_activation_partial_title'))
                                    ->body(__('deletion.bulk_activation_partial_body', [
                                        'updated' => $updatedCount,
                                        'skipped' => count($skippedNames),
                                        'records' => implode($separator, $skippedNames),
                                    ]))
                                    ->send();

                                return;
                            }

                            Notification::make()
                                ->success()
                                ->title(__('app.activated_successfully'))
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('deactivate')
                        ->label(__('app.deactivate_selected'))
                        ->icon('heroicon-m-x-circle')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->visible(static fn (): bool => Auth::user()?->can('update_user') ?? false)
                        ->authorize('update_user')
                        ->action(static function (Collection $records): void {
                            $actor = Auth::user();
                            $actor = $actor instanceof User ? $actor : null;
                            $service = SafeDeletionService::make();

                            $updatedCount = 0;
                            $skippedNames = [];
                            $lastException = null;

                            foreach ($records as $record) {
                                if (! $record instanceof User) {
                                    continue;
                                }

                                try {
                                    $service->deactivate($record, $actor);
                                    $updatedCount++;
                                } catch (DeletionException $e) {
                                    $skippedNames[] = $record->name;
                                    $lastException = $e;
                                }
                            }

                            $separator = app()->getLocale() === 'ar' ? '، ' : ', ';

                            if ($updatedCount === 0 && empty($skippedNames)) {
                                return;
                            }

                            if ($updatedCount === 0) {
                                Notification::make()
                                    ->danger()
                                    ->title(__('deletion.bulk_none_updated_title'))
                                    ->body(count($skippedNames) === 1 && $lastException !== null
                                        ? $lastException->getMessage()
                                        : __('deletion.bulk_none_updated_body', ['records' => implode($separator, $skippedNames)]))
                                    ->send();

                                throw (new Halt)->rollBackDatabaseTransaction(true);
                            }

                            if (! empty($skippedNames)) {
                                Notification::make()
                                    ->warning()
                                    ->title(__('deletion.bulk_deactivation_partial_title'))
                                    ->body(__('deletion.bulk_deactivation_partial_body', [
                                        'updated' => $updatedCount,
                                        'skipped' => count($skippedNames),
                                        'records' => implode($separator, $skippedNames),
                                    ]))
                                    ->send();

                                return;
                            }

                            Notification::make()
                                ->success()
                                ->title(__('app.deactivated_successfully'))
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
