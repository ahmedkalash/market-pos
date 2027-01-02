<?php

namespace App\Filament\Resources\UnitOfMeasures\Schemas;

use App\Models\UnitOfMeasure;
use App\Models\User;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class UnitOfMeasureForm
{
    public static function configure(Schema $schema): Schema
    {
        /** @var User $user */
        $user = Auth::user();

        return $schema
            ->components([
                Select::make('store_id')
                    ->label(__('app.store'))
                    ->relationship('store', lang_suffix('name'), fn (Builder $query, ?Model $record) => $query->active($record?->store_id))
                    ->required(fn () => $user->isCompanyLevel())
                    ->searchable(['name_en', 'name_ar'])
                    ->preload()
                    ->helperText(__('unit_of_measure.store_helper'))
                    ->visible(fn () => $user->isCompanyLevel())
                    ->disabled(fn (string $operation): bool => $operation === 'edit')
                    ->dehydrated(fn (string $operation): bool => $operation !== 'edit'),
                Hidden::make('store_id')
                    ->default(fn () => $user->store_id)
                    ->visible(fn () => $user->isStoreLevel())
                    ->disabled(fn (string $operation): bool => $operation === 'edit')
                    ->dehydrated(fn (string $operation): bool => $operation !== 'edit'),
                TextInput::make('name_ar')
                    ->label(static fn (): string => is_bilingual_enabled() ? __('unit_of_measure.name_ar') : __('app.name'))
                    ->helperText(__('unit_of_measure.name_ar_helper'))
                    ->required()
                    ->maxLength(255),
                TextInput::make('name_en')
                    ->label(__('unit_of_measure.name_en'))
                    ->helperText(__('unit_of_measure.name_en_helper'))
                    ->visible(static fn (): bool => is_bilingual_enabled())
                    ->required(static fn (): bool => is_bilingual_enabled())
                    ->maxLength(255),
                TextInput::make('abbreviation_ar')
                    ->label(static fn (): string => is_bilingual_enabled() ? __('unit_of_measure.abbreviation_ar') : __('unit_of_measure.abbreviation'))
                    ->helperText(static fn (): string => is_bilingual_enabled() ? __('unit_of_measure.abbreviation_ar_helper') : __('unit_of_measure.abbreviation_helper'))
                    ->required()
                    ->maxLength(50),
                TextInput::make('abbreviation_en')
                    ->label(__('unit_of_measure.abbreviation_en'))
                    ->helperText(__('unit_of_measure.abbreviation_en_helper'))
                    ->visible(static fn (): bool => is_bilingual_enabled())
                    ->required(static fn (): bool => is_bilingual_enabled())
                    ->maxLength(50),
                Toggle::make('allow_decimals')
                    ->label(__('unit_of_measure.allow_decimals'))
                    ->helperText(__('unit_of_measure.allow_decimals_helper'))
                    ->default(false)
                    ->live()
                    ->afterStateUpdated(static function (bool $state, Get $get, Set $set): void {
                        if (! $state) {
                            $set('allowed_decimals', 0);

                            return;
                        }

                        if ((int) $get('allowed_decimals') < 1) {
                            $set('allowed_decimals', UnitOfMeasure::MAX_ALLOWED_DECIMALS);
                        }
                    }),
                TextInput::make('allowed_decimals')
                    ->label(__('unit_of_measure.allowed_decimals'))
                    ->helperText(__('unit_of_measure.allowed_decimals_helper', ['max' => UnitOfMeasure::MAX_ALLOWED_DECIMALS]))
                    ->integer()
                    ->minValue(1)
                    ->maxValue(UnitOfMeasure::MAX_ALLOWED_DECIMALS)
                    ->default(0)
                    ->required(static fn (Get $get): bool => (bool) $get('allow_decimals'))
                    ->visible(static fn (Get $get): bool => (bool) $get('allow_decimals'))
                    ->dehydrateStateUsing(static fn (mixed $state, Get $get): int => $get('allow_decimals') ? (int) $state : 0)
                    ->dehydrated(true),
            ]);
    }
}
