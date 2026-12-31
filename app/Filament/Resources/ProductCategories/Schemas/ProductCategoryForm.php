<?php

namespace App\Filament\Resources\ProductCategories\Schemas;

use App\Models\User;
use Auth;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ProductCategoryForm
{
    public static function configure(Schema $schema): Schema
    {
        /** @var User $user */
        $user = Auth::user();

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
                                ->searchable(['name_en', 'name_ar'])
                                ->preload()
                                ->visible(fn () => $user->isCompanyLevel()),
                            Hidden::make('store_id')
                                ->default(fn () => $user->store_id)
                                ->visible(fn () => $user->isStoreLevel()),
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
                                ->relationship(
                                    name: 'parent',
                                    titleAttribute: lang_suffix('name'),
                                    modifyQueryUsing: fn (Builder $query, Select $component) => $query
                                        ->active()
                                        ->where('id', '!=', $component->getRecord()?->id)
                                        ->when(
                                            $component->getRecord(),
                                            fn (Builder $query, $record) => $query->whereNotIn('id', $record->descendants()->withoutGlobalScopes()->pluck('id')->toArray())
                                        )
                                )
                                ->searchable(['name_en', 'name_ar'])
                                ->preload(),
                            Toggle::make('is_active')
                                ->label(__('product_category.active_status'))
                                ->default(true)
                                ->inline(false),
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
