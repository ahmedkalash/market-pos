<?php

namespace App\Filament\Resources\ProductCategories\Schemas;

use App\Filament\Forms\Components\SafeActiveToggle;
use App\Models\User;
use Auth;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ProductCategoryForm
{
    public static function configure(Schema $schema): Schema
    {
        /** @var User $user */
        $user = Auth::user();

        $resolveStoreId = static function (Get $get, ?Model $record) use ($user): ?int {
            $storeId = $get('store_id') ?: $record?->store_id ?: $user->store_id;

            return $storeId ? (int) $storeId : null;
        };

        return $schema
            ->components([
                Section::make(__('product.general_information'))
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(3)->schema([
                            Select::make('store_id')
                                ->label(__('app.store'))
                                ->relationship('store', lang_suffix('name'), fn (Builder $query, ?Model $record) => $query->active($record?->store_id))
                                ->required(fn () => $user->isCompanyLevel())
                                ->live()
                                ->afterStateUpdated(static fn (Set $set) => $set('parent_id', null))
                                ->searchable(['name_en', 'name_ar'])
                                ->preload()
                                ->visible(fn () => $user->isCompanyLevel())
                                ->disabled(fn (string $operation): bool => $operation === 'edit')
                                ->dehydrated(fn (string $operation): bool => $operation !== 'edit'),
                            Hidden::make('store_id')
                                ->default(fn () => $user->store_id)
                                ->visible(fn () => $user->isStoreLevel())
                                ->disabled(fn (string $operation): bool => $operation === 'edit')
                                ->dehydrated(fn (string $operation): bool => $operation !== 'edit'),
                            TextInput::make('name_en')
                                ->label(__('product_category.name_en'))
                                ->visible(static fn (): bool => is_bilingual_enabled())
                                ->required(static fn (): bool => is_bilingual_enabled())
                                ->maxLength(255),
                            TextInput::make('name_ar')
                                ->label(static fn (): string => is_bilingual_enabled() ? __('product_category.name_ar') : __('app.name'))
                                ->required()
                                ->maxLength(255),
                            Select::make('parent_id')
                                ->label(__('product_category.parent_category'))
                                ->placeholder(static fn (Get $get, ?Model $record): string => $resolveStoreId($get, $record) === null ? __('app.select_store_first') : __('product_category.no_parent_category'))
                                ->helperText(static fn (Get $get, ?Model $record): string => $resolveStoreId($get, $record) === null ? __('app.select_store_first') : __('product_category.parent_category_helper'))
                                ->disabled(static fn (Get $get, ?Model $record): bool => $resolveStoreId($get, $record) === null)
                                ->relationship(
                                    name: 'parent',
                                    titleAttribute: lang_suffix('name'),
                                    modifyQueryUsing: static fn (Builder $query, Get $get, ?Model $record): Builder => $query
                                        ->filterByStore($resolveStoreId($get, $record))
                                        ->active($record?->parent_id)
                                        ->when(
                                            $record !== null,
                                            static fn (Builder $q): Builder => $q
                                                ->where('id', '!=', $record->id)
                                                ->whereNotIn('id', $record->descendants()->withoutGlobalScopes()->pluck('id')->toArray())
                                        )
                                )
                                ->searchable(['name_en', 'name_ar'])
                                ->preload(),
                            SafeActiveToggle::make()
                                ->label(__('product_category.active_status')),
                        ]),

                        Grid::make()
                            ->columns(static fn (): int => is_bilingual_enabled() ? 2 : 1)
                            ->schema([
                                Textarea::make('description_en')
                                    ->label(__('product_category.description_en'))
                                    ->visible(static fn (): bool => is_bilingual_enabled())
                                    ->maxLength(65535)
                                    ->columnSpan(1),
                                Textarea::make('description_ar')
                                    ->label(static fn (): string => is_bilingual_enabled() ? __('product_category.description_ar') : __('app.description'))
                                    ->maxLength(65535)
                                    ->columnSpan(1),
                            ]),

                        SpatieMediaLibraryFileUpload::make('image')
                            ->collection('image')
                            ->image()
                            ->imageEditor()
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
