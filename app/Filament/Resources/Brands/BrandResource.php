<?php

namespace App\Filament\Resources\Brands;

use App\Exceptions\DeletionException;
use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Actions\SafeDeleteBulkAction;
use App\Filament\Resources\Brands\Pages\ManageBrands;
use App\Models\Brand;
use App\Models\User;
use App\Services\SafeDeletionService;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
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
                Toggle::make('is_active')
                    ->label(__('brand.is_active'))
                    ->helperText(__('brand.is_active_helper'))
                    ->visible(static fn (): bool => Auth::user()?->isCompanyLevel() ?? false)
                    ->dehydrated(static fn (): bool => Auth::user()?->isCompanyLevel() ?? false)
                    ->default(true)
                    ->required(static fn (): bool => Auth::user()?->isCompanyLevel() ?? false),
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
                ToggleColumn::make('is_active')
                    ->label(__('brand.is_active'))
                    ->disabled(static fn (): bool => ! ((Auth::user()?->isCompanyLevel() ?? false) && (Auth::user()?->can('update_brand') ?? false)))
                    ->updateStateUsing(static function (Brand $record, mixed $state): bool {
                        $actor = Auth::user();
                        $actor = $actor instanceof User ? $actor : null;

                        try {
                            if ((bool) $state) {
                                SafeDeletionService::make()->activate($record, $actor);
                            } else {
                                SafeDeletionService::make()->deactivate($record, $actor);
                            }
                        } catch (DeletionException $e) {
                            Notification::make()
                                ->danger()
                                ->title($e->getTitle())
                                ->body($e->getMessage())
                                ->send();

                            return (bool) $record->fresh()?->is_active;
                        }

                        return (bool) $state;
                    })
                    ->sortable(),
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
                //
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
