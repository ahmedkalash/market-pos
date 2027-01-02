<?php

namespace App\Filament\Resources\Products\RelationManagers;

use App\Enums\AdjustmentReason;
use App\Enums\MovementDirection;
use App\Exceptions\BusinessLogicException;
use App\Exceptions\InsufficientStockException;
use App\Filament\Actions\SafeDeleteAction;
use App\Filament\Actions\SafeDeleteBulkAction;
use App\Filament\Concerns\HandlesBusinessLogicExceptions;
use App\Filament\Forms\Components\SafeActiveToggle;
use App\Filament\Resources\InventoryMovements\InventoryMovementResource;
use App\Filament\Tables\Columns\SafeActiveToggleColumn;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\ProductVariant;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Services\BarcodeLookupService;
use App\Services\InventoryService;
use App\Services\UnitOfMeasureService;
use Auth;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rules\Unique;

class VariantsRelationManager extends RelationManager
{
    use HandlesBusinessLogicExceptions;

    protected static string $relationship = 'variants';

    public array $tempVariantAttributes = [];

    public float $tempOpeningStock = 0;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('product.variants');
    }

    public static function getModelLabel(): ?string
    {
        return __('product.variant');
    }

    public static function getPluralModelLabel(): ?string
    {
        return __('product.variants');
    }

    private function isOwnerStoreActive(): bool
    {
        return (bool) ($this->getOwnerRecord()->store?->is_active ?? true);
    }

    public function form(Schema $schema): Schema
    {
        /** @var User $user */
        $user = auth()->user();
        $companyId = $user->company_id;

        return $schema
            ->components([
                Section::make(__('product.variant_details'))
                    ->compact()
                    ->schema([
                        Textarea::make('name_en')
                            ->label(__('product.variant_name_en'))
                            ->helperText(__('product.variant_name_helper'))
                            ->visible(static fn (): bool => is_bilingual_enabled())
                            ->required(static fn (): bool => is_bilingual_enabled())
                            ->maxLength(255),

                        Textarea::make('name_ar')
                            ->label(static fn (): string => is_bilingual_enabled() ? __('product.variant_name_ar') : __('app.name'))
                            ->helperText(__('product.variant_name_helper'))
                            ->required()
                            ->maxLength(255),

                        Select::make('uom_id')
                            ->label(__('unit_of_measure.unit_of_measure'))
                            ->helperText(__('unit_of_measure.uom_helper'))
                            ->relationship(
                                'unitOfMeasure',
                                lang_suffix('name'),
                                fn (Builder $query): Builder => $query->filterByStore((int) $this->getOwnerRecord()->store_id)
                            )
                            ->required()
                            ->searchable(['name_en', 'name_ar'])
                            ->preload(),

                    ])
                    ->columns(static fn (): int => is_bilingual_enabled() ? 3 : 2),

                Section::make(__('product.inventory'))
                    ->compact()
                    ->schema([
                        TextInput::make('quantity')
                            ->label(fn (string $operation): string => $operation === 'create'
                                ? __('product.opening_stock_quantity')
                                : __('product.current_quantity'))
                            ->hint(fn (string $operation): ?string => $operation !== 'create'
                                ? __('product.quantity_locked_hint')
                                : null)
                            ->hintIcon(
                                fn (string $operation): ?Heroicon => $operation !== 'create' ? Heroicon::LockClosed : null,
                                tooltip: fn (string $operation): ?string => $operation !== 'create' ? __('product.quantity_locked_tooltip') : null,
                            )
                            ->hintColor(fn (string $operation): ?string => $operation !== 'create' ? 'warning' : null)
                            ->helperText(function (string $operation) use ($user): string {
                                if ($operation === 'create') {
                                    return __('product.quantity_create_helper');
                                }

                                return $user->can('adjust_stock')
                                    ? __('product.quantity_edit_helper')
                                    : __('product.quantity_edit_no_permission_helper');
                            })
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->required()
                            ->rule(static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                $uomId = $get('uom_id');
                                if (! $uomId || ! is_numeric($value)) {
                                    return;
                                }

                                $uom = UnitOfMeasure::find((int) $uomId);
                                if (! $uom) {
                                    return;
                                }

                                if ($error = UnitOfMeasureService::make()->validateQuantity($uom, (float) $value, (string) ($get('name') ?: __('product.variant')))) {
                                    $fail($error);
                                }
                            })
                            ->disabled(fn (string $operation): bool => $operation !== 'create')
                            ->dehydrated(fn (string $operation): bool => $operation === 'create'),

                        TextInput::make('low_stock_threshold')
                            ->label(__('product.low_stock_threshold'))
                            ->helperText(__('product.low_stock_threshold_helper'))
                            ->numeric()
                            ->minValue(0)
                            ->nullable(),

                        SafeActiveToggle::make()
                            ->label(__('app.active'))
                            ->helperText(__('product.is_active_helper')),
                    ])
                    ->columns(3),

                Section::make(__('product.pricing'))
                    ->compact()
                    ->schema([
                        // --- Purchase / Cost ---
                        TextInput::make('purchase_price')
                            ->label(__('product.purchase_price'))
                            ->helperText(__('product.purchase_price_helper'))
                            ->numeric()
                            ->minValue(0)
                            ->required()
                            ->prefix(fn () => $user->company->currency_symbol)
                            ->columnSpanFull(),

                        // --- Retail ---
                        TextInput::make('retail_price')
                            ->label(__('product.retail_price'))
                            ->helperText(function (Get $get) {
                                $retail = (float) $get('retail_price');
                                $cost = (float) $get('purchase_price');
                                if ($retail > 0 && $cost > 0) {
                                    $margin = round((($retail - $cost) / $retail) * 100, 1);

                                    return __('product.retail_margin').': '.$margin.'%';
                                }

                                return __('product.retail_price_helper');
                            })
                            ->numeric()
                            ->minValue(0)
                            ->required()
                            ->live(onBlur: true)
                            ->prefix(fn () => $user->company->currency_symbol),

                        Toggle::make('retail_is_price_negotiable')
                            ->label(__('product.retail_is_price_negotiable'))
                            ->helperText(__('product.retail_is_price_negotiable_helper'))
                            ->live()
                            ->default(false),

                        TextInput::make('min_retail_price')
                            ->label(__('product.min_retail_price'))
                            ->helperText(__('product.min_retail_price_helper'))
                            ->numeric()
                            ->minValue(0)
                            ->lte('retail_price')
                            ->required(fn (Get $get) => (bool) $get('retail_is_price_negotiable'))
                            ->prefix(fn () => $user->company->currency_symbol)
                            ->visible(fn (Get $get) => (bool) $get('retail_is_price_negotiable')),

                        // --- Wholesale ---
                        Toggle::make('wholesale_enabled')
                            ->label(__('product.wholesale_enabled'))
                            ->helperText(__('product.wholesale_enabled_helper'))
                            ->live()
                            ->default(false),

                        TextInput::make('wholesale_price')
                            ->label(__('product.wholesale_price'))
                            ->helperText(function (Get $get) {
                                $wholesale = (float) $get('wholesale_price');
                                $cost = (float) $get('purchase_price');
                                if ($wholesale > 0 && $cost > 0) {
                                    $margin = round((($wholesale - $cost) / $wholesale) * 100, 1);

                                    return __('product.wholesale_margin').': '.$margin.'%';
                                }

                                return __('product.wholesale_price_helper');
                            })
                            ->numeric()
                            ->minValue(0)
                            ->required(fn (Get $get) => (bool) $get('wholesale_enabled'))
                            ->live(onBlur: true)
                            ->prefix(fn () => $user->company->currency_symbol)
                            ->visible(fn (Get $get) => (bool) $get('wholesale_enabled')),

                        TextInput::make('wholesale_qty_threshold')
                            ->label(__('product.wholesale_qty_threshold'))
                            ->helperText(__('product.wholesale_qty_threshold_helper'))
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->visible(fn (Get $get) => (bool) $get('wholesale_enabled')),

                        Toggle::make('wholesale_is_price_negotiable')
                            ->label(__('product.wholesale_is_price_negotiable'))
                            ->helperText(__('product.wholesale_is_price_negotiable_helper'))
                            ->live()
                            ->default(false)
                            ->visible(fn (Get $get) => (bool) $get('wholesale_enabled')),

                        TextInput::make('min_wholesale_price')
                            ->label(__('product.min_wholesale_price'))
                            ->helperText(__('product.min_wholesale_price_helper'))
                            ->numeric()
                            ->minValue(0)
                            ->lte('wholesale_price')
                            ->required(fn (Get $get) => (bool) $get('wholesale_enabled') && (bool) $get('wholesale_is_price_negotiable'))
                            ->prefix(fn () => $user->company->currency_symbol)
                            ->visible(fn (Get $get) => (bool) $get('wholesale_enabled') && (bool) $get('wholesale_is_price_negotiable')),
                    ])
                    ->columns(2),

                Section::make(__('product.barcodes').': '.__('product.barcode_input_helper'))
                    ->schema([
                        Repeater::make('barcodes')
                            ->hiddenLabel()
                            ->relationship('barcodes')
                            ->schema([
                                TextInput::make('barcode')
                                    ->hiddenLabel()
                                    ->placeholder(__('product.barcode'))
                                    ->mutateStateForValidationUsing(
                                        static fn (mixed $state): mixed => is_string($state)
                                            ? BarcodeLookupService::make()->normalize($state)
                                            : $state
                                    )
                                    ->dehydrateStateUsing(
                                        static fn (mixed $state): mixed => is_string($state)
                                            ? BarcodeLookupService::make()->normalize($state)
                                            : $state
                                    )
                                    ->required()
                                    ->maxLength(255)
                                    ->rule(static function (TextInput $component): Closure {
                                        return static function (string $attribute, mixed $value, Closure $fail) use ($component): void {
                                            $normalizedValue = is_string($value) ? BarcodeLookupService::make()->normalize($value) : $value;
                                            $repeater = $component->getParentRepeater();

                                            if (blank($normalizedValue) || ! $repeater) {
                                                return;
                                            }

                                            $itemPath = (string) str($component->getStatePath())->after("{$repeater->getStatePath()}.");
                                            $itemKey = (string) str($itemPath)->beforeLast('.barcode');
                                            $siblings = Arr::except($repeater->getRawState(), [$itemKey]);

                                            foreach ($siblings as $sibling) {
                                                $siblingCode = data_get($sibling, 'barcode');
                                                if (is_string($siblingCode) && BarcodeLookupService::make()->normalize($siblingCode) === $normalizedValue) {
                                                    $fail(__('validation.distinct', ['attribute' => $component->getValidationAttribute()]));

                                                    return;
                                                }
                                            }
                                        };
                                    })
                                    ->unique(
                                        table: 'product_barcodes',
                                        column: 'barcode',
                                        ignoreRecord: true,
                                        modifyRuleUsing: fn (Unique $rule): Unique => $rule
                                            ->where('company_id', $this->getOwnerRecord()->company_id)
                                            ->where('store_id', $this->getOwnerRecord()->store_id),
                                    ),
                            ])
                            ->grid(2)
                            ->addActionLabel(__('product.add_barcode'))
                            ->reorderable(false),
                    ])
                    ->columnSpan(1)
                    ->compact(),

                Section::make(__('attribute.attributes').': '.__('product.attribute_values_helper'))
                    ->compact()
                    ->schema([
                        Repeater::make('variant_attributes')
                            ->reorderable(false)
                            ->grid(2)
                            ->hiddenLabel()
                            ->schema([
                                Select::make('attribute_id')
                                    ->label(__('attribute.attribute'))
                                    ->helperText(__('attribute.attribute_helper'))
                                    ->options(fn () => Attribute::query()
                                        ->filterByStore((int) $this->getOwnerRecord()->store_id)
                                        ->pluck(lang_suffix('name'), 'id'))
                                    ->live()
                                    ->required()
                                    ->createOptionForm([
                                        TextInput::make('name_en')
                                            ->label(__('product.name_english'))
                                            ->visible(static fn (): bool => is_bilingual_enabled())
                                            ->required(static fn (): bool => is_bilingual_enabled()),
                                        TextInput::make('name_ar')
                                            ->label(static fn (): string => is_bilingual_enabled() ? __('product.name_arabic') : __('app.name'))
                                            ->required(),
                                    ])
                                    ->createOptionUsing(function (array $data) use ($companyId) {
                                        try {
                                            $attribute = Attribute::create([
                                                'company_id' => $companyId,
                                                'store_id' => $this->getOwnerRecord()->store_id,
                                                'name_en' => is_bilingual_enabled() && filled($data['name_en'] ?? null) ? trim((string) $data['name_en']) : null,
                                                'name_ar' => $data['name_ar'],
                                            ]);

                                            return $attribute->id;
                                        } catch (BusinessLogicException $e) {
                                            Notification::make()
                                                ->danger()
                                                ->title($e->getTitle())
                                                ->body($e->getMessage())
                                                ->send();

                                            throw (new Halt)->rollBackDatabaseTransaction(true);
                                        }
                                    }),

                                Select::make('attribute_value_id')
                                    ->label(__('attribute.value'))
                                    ->helperText(__('attribute.attribute_value_item_helper'))
                                    ->options(function (Get $get) {
                                        if (! $get('attribute_id')) {
                                            return [];
                                        }

                                        return AttributeValue::query()->where('attribute_id', $get('attribute_id'))->pluck(lang_suffix('value'), 'id');
                                    })
                                    ->required()
                                    ->createOptionForm([
                                        TextInput::make('value_en')
                                            ->label(__('attribute.value_en'))
                                            ->visible(static fn (): bool => is_bilingual_enabled())
                                            ->required(static fn (): bool => is_bilingual_enabled()),
                                        TextInput::make('value_ar')
                                            ->label(static fn (): string => is_bilingual_enabled() ? __('attribute.value_ar') : __('attribute.value'))
                                            ->required(),
                                    ])
                                    ->createOptionUsing(function (array $data, Get $get) {
                                        try {
                                            $value = AttributeValue::create([
                                                'attribute_id' => $get('attribute_id'),
                                                'value_en' => is_bilingual_enabled() && filled($data['value_en'] ?? null) ? trim((string) $data['value_en']) : null,
                                                'value_ar' => $data['value_ar'],
                                            ]);

                                            return $value->id;
                                        } catch (BusinessLogicException $e) {
                                            Notification::make()
                                                ->danger()
                                                ->title($e->getTitle())
                                                ->body($e->getMessage())
                                                ->send();

                                            throw (new Halt)->rollBackDatabaseTransaction(true);
                                        }
                                    })
                                    ->disabled(fn (Get $get) => ! $get('attribute_id')),
                            ])
                            ->columns(2)
                            ->columnSpanFull()
                            ->addActionLabel(__('attribute.add_attribute')),
                    ])->columnSpanFull(),

            ]);
    }

    public function table(Table $table): Table
    {
        /** @var User $user */
        $user = Auth::user();

        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with(['store', 'product']))
            ->recordTitleAttribute(lang_suffix('name'))
            ->recordActionsColumnLabel(__('app.actions'))
            ->columns([
                TextColumn::make('name_ar')
                    ->label(__('app.name'))
                    ->description(static function (ProductVariant $record): ?string {
                        $parts = [];

                        if (is_bilingual_enabled() && filled($record->name_en)) {
                            $parts[] = $record->name_en;
                        }

                        if ($record->is_active) {
                            if (! ($record->store?->is_active ?? true)) {
                                $parts[] = __('deletion.store_closed_badge');
                            } elseif (! ($record->product?->is_active ?? true)) {
                                $parts[] = __('deletion.product_inactive_badge');
                            }
                        }

                        return $parts !== [] ? implode(' · ', $parts) : null;
                    })
                    ->searchable(['name_en', 'name_ar'])
                    ->sortable(),

                TextColumn::make(lang_suffix('attributeValues.value'))
                    ->label(__('attribute.attributes'))
                    ->badge()
                    ->color('primary')
                    ->listWithLineBreaks(),

                TextColumn::make('purchase_price')
                    ->label(__('product.purchase_price'))
                    ->formatStateUsing(fn (?string $state) => $state.' '.$user->company->currency_symbol)
                    ->badge()
                    ->color('gray')
                    ->sortable(),

                TextColumn::make('retail_price')
                    ->label(__('product.retail_price'))
                    ->formatStateUsing(fn (?string $state) => $state.' '.$user->company->currency_symbol)
                    ->badge()
                    ->color('success')
                    ->sortable(),

                TextColumn::make('wholesale_price')
                    ->label(__('product.wholesale_price'))
                    ->formatStateUsing(fn (?string $state) => $state ? $state.' '.$user->company->currency_symbol : '—')
                    ->badge()
                    ->color('warning')
                    ->sortable(),

                TextColumn::make('min_retail_price')
                    ->label(__('product.min_retail_price'))
                    ->formatStateUsing(fn (?string $state) => $state ? $state.' '.$user->company->currency_symbol : null)
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('min_wholesale_price')
                    ->label(__('product.min_wholesale_price'))
                    ->formatStateUsing(fn (?string $state) => $state ? $state.' '.$user->company->currency_symbol : '—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('wholesale_qty_threshold')
                    ->label(__('product.wholesale_qty_threshold'))
                    ->numeric(3)
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('retail_margin')
                    ->label(__('product.retail_margin'))
                    ->state(function (ProductVariant $record): ?string {
                        if ($record->retail_price > 0 && $record->purchase_price > 0) {
                            return round((($record->retail_price - $record->purchase_price) / $record->retail_price) * 100, 1).'%';
                        }

                        return null;
                    })
                    ->badge()
                    ->color(function (ProductVariant $record): ?string {
                        if (! $record->retail_price || ! $record->purchase_price) {
                            return null;
                        }
                        $margin = (($record->retail_price - $record->purchase_price) / $record->retail_price) * 100;

                        return match (true) {
                            $margin >= 30 => 'success',
                            $margin >= 15 => 'warning',
                            default => 'danger',
                        };
                    })
                    ->sortable(query: function (Builder $query, string $direction) {
                        $query->orderByRaw('((retail_price - purchase_price) / NULLIF(retail_price, 0)) '.$direction);
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('wholesale_margin')
                    ->label(__('product.wholesale_margin'))
                    ->state(function (ProductVariant $record): ?string {
                        if ($record->wholesale_price > 0 && $record->purchase_price > 0) {
                            return round((($record->wholesale_price - $record->purchase_price) / $record->wholesale_price) * 100, 1).'%';
                        }

                        return null;
                    })
                    ->badge()
                    ->color(function (ProductVariant $record): ?string {
                        if (! $record->wholesale_price || ! $record->purchase_price) {
                            return null;
                        }
                        $margin = (($record->wholesale_price - $record->purchase_price) / $record->wholesale_price) * 100;

                        return match (true) {
                            $margin >= 30 => 'success',
                            $margin >= 15 => 'warning',
                            default => 'danger',
                        };
                    })
                    ->sortable(query: function (Builder $query, string $direction) {
                        $query->orderByRaw('((wholesale_price - purchase_price) / NULLIF(wholesale_price, 0)) '.$direction);
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('quantity')
                    ->label(__('product.stock'))
                    ->formatStateUsing(static fn (mixed $state, ProductVariant $record): string => number_format((float) $state, $record->unitOfMeasure?->getEffectiveAllowedDecimals() ?? 0))
                    ->sortable()
                    ->color(fn (ProductVariant $record): ?string => $record->isLowStock() ? 'danger' : null),

                TextColumn::make(lang_suffix('unitOfMeasure.abbreviation'))
                    ->label(__('unit_of_measure.uom'))
                    ->badge()
                    ->color('gray'),

                ToggleColumn::make('retail_is_price_negotiable')
                    ->label(__('product.negotiable'))
                    ->disabled(fn (): bool => ! (Auth::user()?->can('update_product') ?? false) || ! $this->isOwnerStoreActive())
                    ->toggleable(isToggledHiddenByDefault: true),

                ToggleColumn::make('wholesale_is_price_negotiable')
                    ->label(__('product.wholesale_is_price_negotiable'))
                    ->disabled(fn (): bool => ! (Auth::user()?->can('update_product') ?? false) || ! $this->isOwnerStoreActive())
                    ->toggleable(isToggledHiddenByDefault: true),

                ToggleColumn::make('wholesale_enabled')
                    ->label(__('product.wholesale_enabled'))
                    ->disabled(fn (): bool => ! (Auth::user()?->can('update_product') ?? false) || ! $this->isOwnerStoreActive())
                    ->toggleable(isToggledHiddenByDefault: true),

                SafeActiveToggleColumn::make()
                    ->label(__('app.active'))
                    ->permission('update_product'),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label(__('app.active')),

                TernaryFilter::make('retail_is_price_negotiable')
                    ->label(__('product.negotiable')),

                Filter::make('retail_price_range')
                    ->label(__('product.retail_price_range'))
                    ->columnSpan(2)
                    ->columns(2)
                    ->schema([
                        TextInput::make('retail_price_from')
                            ->label(__('product.retail_price_from'))
                            ->numeric()
                            ->minValue(0)
                            ->prefix(fn () => $user->company->currency_symbol),
                        TextInput::make('retail_price_to')
                            ->label(__('product.retail_price_to'))
                            ->numeric()
                            ->minValue(0)
                            ->prefix(fn () => $user->company->currency_symbol),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                filled($data['retail_price_from']),
                                fn (Builder $q) => $q->where('retail_price', '>=', $data['retail_price_from'])
                            )
                            ->when(
                                filled($data['retail_price_to']),
                                fn (Builder $q) => $q->where('retail_price', '<=', $data['retail_price_to'])
                            );
                    })
                    ->indicateUsing(function (array $data) use ($user): array {
                        $indicators = [];
                        $symbol = $user->company->currency_symbol;

                        if (filled($data['retail_price_from'])) {
                            $indicators[] = __('product.price_from').': '.$data['retail_price_from'].' '.$symbol;
                        }

                        if (filled($data['retail_price_to'])) {
                            $indicators[] = __('product.price_to').': '.$data['retail_price_to'].' '.$symbol;
                        }

                        return $indicators;
                    }),

                TernaryFilter::make('wholesale_enabled')
                    ->label(__('product.wholesale_enabled')),

                TernaryFilter::make('wholesale_is_price_negotiable')
                    ->label(__('product.wholesale_is_price_negotiable')),

                SelectFilter::make('uom_id')
                    ->label(__('unit_of_measure.unit_of_measure'))
                    ->relationship(
                        'unitOfMeasure',
                        lang_suffix('name'),
                        fn (Builder $query): Builder => $query->filterByStore((int) $this->getOwnerRecord()->store_id)
                    )
                    ->searchable(['name_en', 'name_ar'])
                    ->preload(),

                Filter::make('purchase_price_range')
                    ->label(__('product.purchase_price_range'))
                    ->columnSpan(2)
                    ->columns(2)
                    ->schema([
                        TextInput::make('purchase_price_from')
                            ->label(__('product.purchase_price_from'))
                            ->numeric()
                            ->minValue(0)
                            ->prefix(fn () => $user->company->currency_symbol),
                        TextInput::make('purchase_price_to')
                            ->label(__('product.purchase_price_to'))
                            ->numeric()
                            ->minValue(0)
                            ->prefix(fn () => $user->company->currency_symbol),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                filled($data['purchase_price_from']),
                                fn (Builder $q) => $q->where('purchase_price', '>=', $data['purchase_price_from'])
                            )
                            ->when(
                                filled($data['purchase_price_to']),
                                fn (Builder $q) => $q->where('purchase_price', '<=', $data['purchase_price_to'])
                            );
                    })
                    ->indicateUsing(function (array $data) use ($user): array {
                        $indicators = [];
                        $symbol = $user->company->currency_symbol;

                        if (filled($data['purchase_price_from'])) {
                            $indicators[] = __('product.purchase_price_from').': '.$data['purchase_price_from'].' '.$symbol;
                        }

                        if (filled($data['purchase_price_to'])) {
                            $indicators[] = __('product.purchase_price_to').': '.$data['purchase_price_to'].' '.$symbol;
                        }

                        return $indicators;
                    }),

                Filter::make('barcode')
                    ->schema([
                        TextInput::make('barcode')
                            ->label(__('product.barcode')),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['barcode'])) {
                            return $query;
                        }

                        return $query->whereHas('barcodes', function (Builder $query) use ($data) {
                            $query->where('barcode', $data['barcode']);
                        });
                    }),

                Filter::make('attributes')
                    ->label(__('attribute.attributes'))
                    ->columnSpan(2)
                    ->columns(2)
                    ->schema([
                        Select::make('attribute_id')
                            ->label(__('attribute.attribute'))
                            ->options(fn () => Attribute::query()
                                ->filterByStore((int) $this->getOwnerRecord()->store_id)
                                ->pluck(lang_suffix('name'), 'id'))
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('attribute_value_id', null)),
                        Select::make('attribute_value_id')
                            ->label(__('attribute.value'))
                            ->options(function (Get $get) {
                                if (! $get('attribute_id')) {
                                    return [];
                                }

                                return AttributeValue::query()->where('attribute_id', $get('attribute_id'))
                                    ->pluck(lang_suffix('value'), 'id');
                            })
                            ->multiple()
                            ->preload()
                            ->disabled(fn (Get $get) => ! $get('attribute_id')),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (empty($data['attribute_value_id'])) {
                            return $query;
                        }

                        return $query->whereHas('attributeValues', function (Builder $query) use ($data) {
                            $query->whereIn('attribute_values.id', (array) $data['attribute_value_id']);
                        });
                    })
                    ->indicateUsing(function (array $data): array {
                        if (empty($data['attribute_value_id'])) {
                            return [];
                        }

                        $attribute = Attribute::query()->find($data['attribute_id']);
                        $values = AttributeValue::query()->whereIn('id', (array) $data['attribute_value_id'])
                            ->pluck(lang_suffix('value'))
                            ->implode(', ');

                        return [
                            ($attribute?->{lang_suffix('name')} ?? __('attribute.attribute')).': '.$values,
                        ];
                    }),

                Filter::make('low_stock')
                    ->label(__('product.low_stock'))
                    ->schema([
                        Toggle::make('low_stock')
                            ->label(__('product.low_stock'))
                            ->default(false),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (! ($data['low_stock'] ?? false)) {
                            return $query;
                        }

                        return $query->whereNotNull('low_stock_threshold')
                            ->whereColumn('quantity', '<=', 'low_stock_threshold');
                    })
                    ->indicateUsing(function (array $data): array {
                        if (! ($data['low_stock'] ?? false)) {
                            return [];
                        }

                        return [__('product.low_stock_threshold')];
                    }),

                Filter::make('out_of_stock')
                    ->label(__('product.out_of_stock'))
                    ->schema([
                        Toggle::make('out_of_stock')
                            ->label(__('product.out_of_stock'))
                            ->default(false),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (! ($data['out_of_stock'] ?? false)) {
                            return $query;
                        }

                        return $query->where('quantity', '<=', 0);
                    })
                    ->indicateUsing(function (array $data): array {
                        if (! ($data['out_of_stock'] ?? false)) {
                            return [];
                        }

                        return [__('product.out_of_stock')];
                    }),

                Filter::make('no_barcode')
                    ->label(__('product.no_barcode'))
                    ->schema([
                        Toggle::make('no_barcode')
                            ->label(__('product.no_barcode'))
                            ->default(false),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (! ($data['no_barcode'] ?? false)) {
                            return $query;
                        }

                        return $query->whereDoesntHave('barcodes');
                    })
                    ->indicateUsing(function (array $data): array {
                        if (! ($data['no_barcode'] ?? false)) {
                            return [];
                        }

                        return [__('product.no_barcode')];
                    }),

            ])
            ->filtersLayout(FiltersLayout::Modal)
            ->filtersFormColumns(4)
            ->headerActions([
                CreateAction::make()
                    ->visible(fn (): bool => $this->isOwnerStoreActive())
                    ->modalWidth(Width::SevenExtraLarge)
                    ->label(__('product.add_variant'))
                    ->mutateDataUsing(function (array $data): array {
                        $data['store_id'] = $this->getOwnerRecord()->store_id;
                        $data['company_id'] = $this->getOwnerRecord()->company_id;

                        $this->tempVariantAttributes = $data['variant_attributes'] ?? [];
                        unset($data['variant_attributes']);

                        $this->tempOpeningStock = (float) ($data['quantity'] ?? 0);
                        $data['quantity'] = 0; // Set to 0 so the ledger is the only source of truth

                        return $data;
                    })
                    ->after(function (Model $record) {
                        $valueIds = collect($this->tempVariantAttributes)->pluck('attribute_value_id')->filter();
                        $record->attributeValues()->sync($valueIds);

                        if ($this->tempOpeningStock > 0) {
                            InventoryService::make()->setOpeningStock(
                                variant: $record,
                                quantity: $this->tempOpeningStock,
                                notes: 'Initial stock during variant creation'
                            );
                        }
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make()
                        ->visible(fn (): bool => $this->isOwnerStoreActive())
                        ->modalWidth(Width::SevenExtraLarge)
                        ->mutateRecordDataUsing(function (array $data, Model $record): array {
                            $data['variant_attributes'] = $record->attributeValues->map(function ($value) {
                                return [
                                    'attribute_id' => $value->attribute_id,
                                    'attribute_value_id' => $value->id,
                                ];
                            })->toArray();

                            return $data;
                        })
                        ->mutateDataUsing(function (array $data): array {
                            $this->tempVariantAttributes = $data['variant_attributes'] ?? [];
                            unset($data['variant_attributes']);

                            return $data;
                        })
                        ->after(function (Model $record) {
                            $valueIds = collect($this->tempVariantAttributes)->pluck('attribute_value_id')->filter();

                            $record->attributeValues()->sync($valueIds);
                        }),
                    SafeDeleteAction::make()
                        ->authorize('delete_product')
                        ->visible(static fn (): bool => Auth::user()?->can('delete_product') ?? false),

                    Action::make('adjustStock')
                        ->visible(fn (): bool => $this->isOwnerStoreActive())
                        ->label(__('inventory.adjust_stock'))
                        ->icon(Heroicon::AdjustmentsHorizontal)
                        ->color('warning')
                        ->authorize('adjust_stock')
                        ->modalWidth(Width::Large)
                        ->schema([
                            Select::make('direction')
                                ->label(__('inventory.direction'))
                                ->options([
                                    MovementDirection::In->value => __('inventory.add'),
                                    MovementDirection::Out->value => __('inventory.subtract'),
                                ])
                                ->required()
                                ->live(),

                            TextInput::make('quantity')
                                ->label(__('inventory.quantity'))
                                ->numeric()
                                ->required()
                                ->step(static fn (ProductVariant $record): string => $record->unitOfMeasure
                                    ? UnitOfMeasureService::make()->getQuantityStep($record->unitOfMeasure)
                                    : '1')
                                ->rules(['min:0.001'])
                                ->rule(static fn (ProductVariant $record): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                                    if (! is_numeric($value) || ! $record->unitOfMeasure) {
                                        return;
                                    }

                                    if ($error = UnitOfMeasureService::make()->validateQuantity($record->unitOfMeasure, (float) $value, $record->full_qualified_name)) {
                                        $fail($error);
                                    }
                                }),

                            Select::make('reason')
                                ->label(__('inventory.reason'))
                                ->options(collect(AdjustmentReason::cases())->mapWithKeys(
                                    fn (AdjustmentReason $r) => [$r->value => __('inventory.'.$r->value)]
                                ))
                                ->required()
                                ->live(),

                            Textarea::make('notes')
                                ->label(__('inventory.notes'))
                                ->required(fn (Get $get): bool => $get('reason') === AdjustmentReason::Other->value)
                                ->rows(3),
                        ])
                        ->action(function (array $data, ProductVariant $record) {
                            $service = InventoryService::make();

                            $quantity = (float) $data['quantity'];
                            $direction = MovementDirection::from($data['direction']);
                            $reason = AdjustmentReason::from($data['reason']);

                            try {
                                $service->adjustStock(
                                    variant: $record,
                                    quantity: $quantity,
                                    direction: $direction,
                                    reason: $reason,
                                    notes: $data['notes'] ?? null,
                                );

                                Notification::make()
                                    ->success()
                                    ->title(__('inventory.stock_adjusted'))
                                    ->send();
                            } catch (InsufficientStockException) {
                                Notification::make()
                                    ->danger()
                                    ->title(__('inventory.insufficient_stock'))
                                    ->send();

                                throw (new Halt)->rollBackDatabaseTransaction(true);
                            }
                        })
                        ->requiresConfirmation(),

                    Action::make('viewHistory')
                        ->label(__('inventory.movement_history'))
                        ->icon('heroicon-o-clock')
                        ->color('gray')
                        ->visible(fn () => $user->can('view_inventory_movement'))
                        ->url(fn (ProductVariant $record): string => InventoryMovementResource::getUrl('index', [
                            'tableFilters' => [
                                'variant_id' => [
                                    'value' => $record->id,
                                ],
                            ],
                        ])),
                ]),

            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    SafeDeleteBulkAction::make()
                        ->authorize('delete_any_product')
                        ->visible(static fn (): bool => Auth::user()?->can('delete_any_product') ?? false),
                ]),
            ]);
    }
}
