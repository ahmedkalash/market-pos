<?php

namespace App\Filament\Resources\Products\Schemas;

use App\Filament\Forms\Components\SafeActiveToggle;
use App\Filament\Schemas\Components\StoreClosedCallout;
use App\Models\User;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class ProductForm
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
                StoreClosedCallout::forProduct(),

                // Main column (2/3)
                Section::make(__('product.general_information'))
                    ->compact()
                    ->schema([
                        TextInput::make('name_ar')
                            ->label(static fn (): string => is_bilingual_enabled() ? __('product.name_arabic') : __('app.name'))
                            ->helperText(__('product.name_ar_helper'))
                            ->required()
                            ->maxLength(255),

                        TextInput::make('name_en')
                            ->label(__('product.name_english'))
                            ->helperText(__('product.name_en_helper'))
                            ->visible(static fn (): bool => is_bilingual_enabled())
                            ->required(static fn (): bool => is_bilingual_enabled())
                            ->maxLength(255),

                        Textarea::make('description_ar')
                            ->label(static fn (): string => is_bilingual_enabled() ? __('product.description_ar') : __('app.description'))
                            ->helperText(__('product.description_ar_helper'))
                            ->rows(2),

                        Textarea::make('description_en')
                            ->label(__('product.description_en'))
                            ->helperText(__('product.description_en_helper'))
                            ->visible(static fn (): bool => is_bilingual_enabled())
                            ->rows(2),
                    ])
                    ->columns(static fn (): int => is_bilingual_enabled() ? 2 : 1),

                // Sidebar (1/3)
                Section::make(__('product.organization'))
                    ->compact()
                    ->schema([
                        Select::make('store_id')
                            ->label(__('app.store'))
                            ->relationship('store', lang_suffix('name'), fn (Builder $query, ?Model $record) => $query->active($record?->store_id))
                            ->required()
                            ->live()
                            ->afterStateUpdated(static fn (Set $set) => $set('category_id', null))
                            ->searchable(['name_en', 'name_ar'])
                            ->preload()
                            ->visible(fn () => $user->isCompanyLevel())
                            ->disabled(fn (string $operation): bool => $operation === 'edit')
                            ->dehydrated(fn (string $operation): bool => $operation !== 'edit'),

                        Hidden::make('store_id')
                            ->default($user->store_id)
                            ->visible(fn () => $user->isStoreLevel())
                            ->disabled(fn (string $operation): bool => $operation === 'edit')
                            ->dehydrated(fn (string $operation): bool => $operation !== 'edit'),

                        Select::make('category_id')
                            ->label(__('product_category.category'))
                            ->placeholder(static fn (Get $get, ?Model $record): ?string => $resolveStoreId($get, $record) === null ? __('app.select_store_first') : null)
                            ->helperText(static fn (Get $get, ?Model $record): string => $resolveStoreId($get, $record) === null ? __('app.select_store_first') : __('product_category.category_helper'))
                            ->disabled(static fn (Get $get, ?Model $record): bool => $resolveStoreId($get, $record) === null)
                            ->relationship(
                                'category',
                                lang_suffix('name'),
                                static fn (Builder $query, Get $get, ?Model $record): Builder => $query
                                    ->filterByStore($resolveStoreId($get, $record))
                                    ->active($record?->category_id)
                            )
                            ->searchable(['name_en', 'name_ar'])
                            ->preload()
                            ->nullable(),

                        Select::make('brand_id')
                            ->label(__('brand.brand'))
                            ->relationship('brand', lang_suffix('name'), fn (Builder $query, ?Model $record) => $query->active($record?->brand_id))
                            ->searchable(['name_en', 'name_ar'])
                            ->preload()
                            ->nullable(),

                        SafeActiveToggle::make()
                            ->label(__('app.active'))
                            ->helperText(__('product.is_active_helper')),

                    ])
                    ->columns(2),

            ]);
    }
}
