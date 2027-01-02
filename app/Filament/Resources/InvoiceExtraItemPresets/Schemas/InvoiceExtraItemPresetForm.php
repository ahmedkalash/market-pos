<?php

namespace App\Filament\Resources\InvoiceExtraItemPresets\Schemas;

use App\Enums\ExtraItemActionType;
use App\Enums\InvoiceType;
use App\Filament\Forms\Components\SafeActiveToggle;
use App\Models\User;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class InvoiceExtraItemPresetForm
{
    public static function configure(Schema $schema): Schema
    {
        /** @var User $user */
        $user = Auth::user()->load('company');

        return $schema
            ->components([
                Section::make(__('app.details'))
                    ->schema([
                        static::getStoreIDInput($user),
                        TextInput::make('name')
                            ->label(__('app.name'))
                            ->required()
                            ->maxLength(255),
                        Select::make('action_type')
                            ->label(__('extra_item.action_type'))
                            ->options(ExtraItemActionType::class)
                            ->required(),
                        TextInput::make('amount')
                            ->label(__('app.amount'))
                            ->required()
                            ->prefix($user->company->currency_symbol ?? 'ج.م')
                            ->numeric()
                            ->minValue(0),
                        Select::make('invoice_type')
                            ->label(__('extra_item.invoice_type'))
                            ->options(InvoiceType::class)
                            ->required(),
                        SafeActiveToggle::make()
                            ->label(__('app.is_active')),
                        Textarea::make('notes')
                            ->label(__('app.notes'))
                            ->maxLength(65535)
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }

    protected static function getStoreIDInput(User $user)
    {
        if ($user->isStoreLevel()) {
            return Hidden::make('store_id')
                ->required()
                ->default($user->store_id)
                ->disabled(fn (string $operation): bool => $operation === 'edit')
                ->dehydrated(fn (string $operation): bool => $operation !== 'edit');
        }

        return Select::make('store_id')
            ->label(__('app.store'))
            ->relationship('store', lang_suffix('name'), fn (Builder $query, ?Model $record) => $query->active($record?->store_id))
            ->searchable(['name_en', 'name_ar'])
            ->preload()
            ->required()
            ->disabled(fn (string $operation): bool => $operation === 'edit')
            ->dehydrated(fn (string $operation): bool => $operation !== 'edit')
            ->helperText(__('sale_return.store_helper'));
    }
}
