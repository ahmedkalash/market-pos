<?php

namespace App\Filament\Resources\Stores\RelationManagers;

use App\Enums\Roles;
use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Actions\SafeDeleteBulkAction;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\AssociateAction;
use Filament\Actions\BulkActionGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Role;

class UsersRelationManager extends RelationManager
{
    protected static string $relationship = 'users';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('store_settings.users');
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordActionsColumnLabel(__('app.actions'))
            ->recordTitleAttribute('name')
            ->recordUrl(fn (User $record): string => UserResource::getUrl('edit', ['record' => $record]))
            ->columns([
                TextColumn::make('name')
                    ->label(__('app.name'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('email')
                    ->label(__('app.email'))
                    ->searchable(),

                TextColumn::make('roles.name')
                    ->label(__('app.role'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => is_standard_role($state) ? __('roles.'.$state) : $state),

                IconColumn::make('is_active')
                    ->label(__('app.active'))
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('role')
                    ->label(__('app.role'))
                    ->relationship('roles', 'name', function (Builder $query) {
                        return $query->where('roles.company_id', auth()->user()->company_id)
                            ->where('name', '!=', Roles::COMPANY_ADMIN->value);
                    })
                    ->getOptionLabelFromRecordUsing(fn (Role $record) => is_standard_role($record->name) ? __('roles.'.$record->name) : $record->name)
                    ->multiple()
                    ->preload(),

                TernaryFilter::make('is_active')
                    ->label(__('app.active')),
            ])
            ->headerActions([
                AssociateAction::make()
                    ->visible(fn (): bool => (auth()->user()?->can('update_store') ?? false) && (bool) $this->getOwnerRecord()->is_active)
                    ->label(__('store_settings.actions.add_user_to_store'))
                    ->preloadRecordSelect()
                    ->recordSelectOptionsQuery(function (Builder $query): Builder {
                        /** @var User|null $actor */
                        $actor = Auth::user();

                        if (! $actor || ! (bool) $this->getOwnerRecord()->is_active) {
                            return $query->whereKey([]);
                        }

                        $query->active()
                            ->where('users.id', '!=', $actor->id)
                            ->where('users.company_id', $actor->company_id)
                            ->whereDoesntHave('roles', static fn (Builder $q) => $q->where('name', Roles::COMPANY_ADMIN->value));

                        if ($actor->isStoreLevel()) {
                            $query->where('users.store_id', $actor->store_id);

                            if (! $actor->isStoreManager()) {
                                $query->whereDoesntHave('roles', static fn (Builder $q) => $q->where('name', Roles::STORE_MANAGER->value));
                            }
                        }

                        return $query;
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('edit')
                        ->label(__('filament-actions::edit.single.label'))
                        ->icon(Heroicon::PencilSquare)
                        ->color('primary')
                        ->visible(static fn (User $record): bool => UserResource::canEdit($record))
                        ->url(static fn (User $record): string => UserResource::getUrl('edit', ['record' => $record])),
                    SafeDeleteAction::make()
                        ->authorize(static fn (User $record): bool => UserResource::canDelete($record))
                        ->visible(static fn (User $record): bool => UserResource::canDelete($record)),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    SafeDeleteBulkAction::make()
                        ->authorize(static fn (): bool => UserResource::canDeleteAny())
                        ->visible(static fn (): bool => UserResource::canDeleteAny()),
                ]),
            ]);
    }
}
