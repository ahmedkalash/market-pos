<?php

namespace App\Filament\Resources\PurchaseReturns\Schemas;

use App\Enums\ExtraItemActionType;
use App\Enums\SoundType;
use App\Filament\Helpers\BarcodeScannerInput;
use App\Filament\Helpers\ReturnInactiveItemHelper;
use App\Filament\Schemas\Components\StoreClosedCallout;
use App\Models\InvoiceExtraItemPreset;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\User;
use App\Services\PurchaseInvoiceService;
use App\Services\UnitOfMeasureService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

class PurchaseReturnForm
{
    public static function configure(Schema $schema): Schema
    {
        /** @var User $user */
        $user = Auth::user()->load('company');

        $inactiveItemNamesCache = [];
        $resolveInactiveItemNames = static function (Get $get) use (&$inactiveItemNamesCache): array {
            $items = (array) ($get('items') ?? []);
            $cacheKey = (string) json_encode($items);

            return $inactiveItemNamesCache[$cacheKey] ??= ReturnInactiveItemHelper::inactiveItemNamesFromFormItems($items);
        };

        return $schema->components([
            StoreClosedCallout::forDocument(),
            Fieldset::make('global_disable')
                ->hiddenLabel()
                ->extraAttributes([
                    'wire:loading.attr' => 'disabled',
                    'class' => 'contents',
                ])
                ->columnSpanFull()
                ->schema([
                    Section::make(__('purchase_return.purchase_return'))
                        ->compact()
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->columnSpanFull()
                        ->columns(4)
                        ->schema([
                            Hidden::make('original_invoice_id')
                                ->default(function (): ?int {
                                    $invoiceId = static::getOriginalInvoiceIdFromRequest();
                                    $invoice = $invoiceId ? PurchaseInvoice::query()->with('store')->returnable()->find($invoiceId) : null;

                                    return ($invoice && ($invoice->store?->is_active ?? false)) ? $invoice->id : null;
                                })
                                ->required(),

                            TextInput::make('invoice_number_input')
                                ->label(__('purchase_return.original_invoice_id'))
                                ->required()
                                ->default(function () {
                                    // TODO: Refactor this to use a centralized getCachedOriginalInvoice method like SaleReturnInvoiceForm
                                    $invoiceId = static::getOriginalInvoiceIdFromRequest();
                                    $invoice = $invoiceId ? PurchaseInvoice::query()->with('store')->returnable()->find($invoiceId) : null;

                                    return ($invoice && ($invoice->store?->is_active ?? false)) ? $invoice->invoice_number : null;
                                })
                                ->live(onBlur: true)
                                ->stateBindingModifiers(['blur', 'trim'])
                                ->afterStateUpdated(function ($state, Get $get, Set $set, $livewire) {
                                    $set('items', []); // clear items
                                    self::clearOriginalInvoiceMetadata($set);
                                    static::calcTotalAmount($get, $set);

                                    if ($state) {
                                        $invoice = PurchaseInvoice::query()
                                            ->with('store')
                                            ->returnable()
                                            ->where('invoice_number', $state)
                                            ->first();

                                        if ($invoice && ! ($invoice->store?->is_active ?? false)) {
                                            Notification::make()
                                                ->danger()
                                                ->title(__('app.operation_failed'))
                                                ->body(__('deletion.inactive_store_operation_not_allowed'))
                                                ->send();
                                            SoundType::Error->dispatch($livewire);
                                        } elseif ($invoice) {
                                            self::hydrateOriginalInvoiceMetadata($set, $invoice);
                                            Notification::make()->success()->title(__('purchase_return.invoice_found_success'))->send();
                                            SoundType::ScanAdd->dispatch($livewire);
                                        } else {
                                            Notification::make()->warning()->title(__('purchase_return.invoice_not_found'))->send();
                                            SoundType::Error->dispatch($livewire);
                                        }
                                    }
                                })
                                ->formatStateUsing(fn ($state, $record) => $record ? $record->originalInvoice?->invoice_number : $state)
                                ->dehydrated(false)
                                ->helperText(__('purchase_return.invoice_search_helper'))
                                ->prefixAction(
                                    Action::make('search')
                                        ->icon('heroicon-m-magnifying-glass')
                                        ->label(__('purchase_return.search'))
                                )
                                ->columnSpan(1),

                            Select::make('vendor_id')
                                ->label(__('purchase_return.vendor'))
                                ->relationship('vendor', 'name')
                                ->default(function () {
                                    // TODO: Refactor this to use a centralized getCachedOriginalInvoice method like SaleReturnInvoiceForm
                                    $invoiceId = static::getOriginalInvoiceIdFromRequest();
                                    $invoice = $invoiceId ? PurchaseInvoice::query()->with('store')->returnable()->find($invoiceId) : null;

                                    return ($invoice && ($invoice->store?->is_active ?? false)) ? $invoice->vendor_id : null;
                                })
                                ->required()
                                ->disabled()
                                ->dehydrated()
                                ->columnSpan(1),

                            static::getStoreIDInput($user),

                            DatePicker::make('returned_at')
                                ->label(__('purchase_return.returned_at'))
                                ->helperText(__('purchase_return.returned_at_helper'))
                                ->required()
                                ->displayFormat('d/m/Y')
                                ->default(now())
                                ->maxDate(now())
                                ->columnSpan(1),

                            Textarea::make('return_reason')
                                ->label(__('purchase_return.return_reason'))
                                ->helperText(__('purchase_return.return_reason_helper'))
                                ->required()
                                ->rows(1)
                                ->columnSpan(2),

                            Textarea::make('notes')
                                ->label(__('purchase_return.notes'))
                                ->helperText(__('purchase_return.notes_helper'))
                                ->rows(1)
                                ->columnSpan(2),
                        ]),

                    Section::make(__('purchase_return.items'))
                        ->compact()
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->columnSpanFull()
                        ->columns(2)
                        ->headerActions([
                            Action::make('add_all_items')
                                ->label(__('purchase_return.return_all_items'))
                                ->icon('heroicon-o-bars-arrow-down')
                                ->color('primary')
                                ->action(function (Get $get, Set $set) {
                                    $invoiceId = $get('original_invoice_id');
                                    if (! $invoiceId) {
                                        return;
                                    }

                                    $invoice = PurchaseInvoice::with(['items.variant.product', 'items.variant.barcodes'])->find($invoiceId);
                                    if (! $invoice) {
                                        return;
                                    }

                                    $items = static::getAllInvoiceItemsForReturn($invoice);
                                    $set('items', $items);
                                    static::calcTotalAmount($get, $set);
                                })
                                ->visible(
                                    fn (Get $get, $livewire) => filled($get('original_invoice_id')) &&
                                        ! ($livewire instanceof ViewRecord)
                                ),
                        ])
                        ->schema([
                            BarcodeScannerInput::make()
                                ->helperText(__('purchase_return.barcode_scanner_helper'))
                                ->requireStock(false)
                                ->requireActive(false)
                                ->visible(
                                    fn (Get $get, $livewire): bool => filled($get('original_invoice_id')) &&
                                        ! ($livewire instanceof ViewRecord)
                                )
                                ->onFound(static fn (ProductVariant $variant, Get $get, Set $set, mixed $livewire) => static::addScannedVariantToReturn($variant, $get, $set, $livewire)),

                            Select::make('product_search')
                                ->allowHtml()
                                ->columnSpan(1)
                                ->label(__('purchase_return.search_by_product'))
                                ->placeholder(__('purchase_return.search_by_product_placeholder'))
                                ->helperText(__('purchase_return.search_by_product_helper'))
                                ->visible(
                                    fn (Get $get, $livewire) => filled($get('original_invoice_id')) &&
                                        ! ($livewire instanceof ViewRecord)
                                )
                                ->options(function (Get $get): array {
                                    $invoiceId = $get('original_invoice_id');
                                    if (! $invoiceId) {
                                        return [];
                                    }

                                    return PurchaseInvoiceItem::with(['variant.product', 'variant.barcodes'])
                                        ->where('purchase_invoice_id', $invoiceId)
                                        ->get()
                                        ->mapWithKeys(static fn (PurchaseInvoiceItem $item): array => [
                                            $item->id => static::formatProductSearchOptionLabel($item),
                                        ])
                                        ->toArray();
                                })
                                ->getSearchResultsUsing(function (string $search, Get $get): array {
                                    $invoiceId = $get('original_invoice_id');
                                    if (! $invoiceId || blank($search)) {
                                        return [];
                                    }

                                    return PurchaseInvoiceItem::with(['variant.product', 'variant.barcodes'])
                                        ->where('purchase_invoice_id', $invoiceId)
                                        ->whereHas('variant', static fn (Builder $query) => $query->fullNameSearch($search))
                                        ->get()
                                        ->mapWithKeys(static fn (PurchaseInvoiceItem $item): array => [
                                            $item->id => static::formatProductSearchOptionLabel($item),
                                        ])
                                        ->toArray();
                                })
                                ->searchable()
                                ->live()
                                ->preload()
                                ->afterStateUpdated(function ($state, Set $set, Get $get, $livewire) {
                                    if (! $state) {
                                        return;
                                    }
                                    $set('product_search', null);

                                    $originalItem = PurchaseInvoiceItem::with(['variant.product', 'variant.barcodes'])->find($state);
                                    if (! $originalItem) {
                                        return;
                                    }

                                    static::addOriginalItemToReturn($originalItem, $get, $set, $livewire);
                                }),

                            Callout::make(__('purchase_return.inactive_items_banner_title'))
                                ->description(static fn (Get $get): string => __('purchase_return.inactive_items_banner_body', [
                                    'items' => implode(', ', $resolveInactiveItemNames($get)),
                                ]))
                                ->icon('heroicon-m-exclamation-triangle')
                                ->warning()
                                ->columnSpanFull()
                                ->visible(static fn (Get $get, ?Model $record): bool => ! ($record?->isFinalized() ?? false)
                                    && $resolveInactiveItemNames($get) !== []),

                            Repeater::make('items')
                                ->columnSpanFull()
                                ->relationship('items')
                                ->mutateRelationshipDataBeforeFillUsing(function (array $data, Model $record): array {
                                    $variant = ProductVariant::with(['product', 'barcodes'])->find($data['product_variant_id'] ?? null);

                                    if ($variant) {
                                        $data['product_name'] = $variant->full_qualified_name;
                                        $data['barcodes'] = $variant->getAllBarcodesAsArray();
                                    }

                                    $originalItem = PurchaseInvoiceItem::query()->find($data['original_item_id']);
                                    if ($originalItem) {
                                        $data['max_returnable'] = $originalItem->getRemainingReturnableQuantity($record->id);
                                    }

                                    return $data;
                                })
                                ->hiddenLabel()
                                ->compact()
                                ->deleteAction(
                                    fn (Action $action) => $action->after(function (Get $get, Set $set) {
                                        static::calcTotalAmount($get, $set);
                                    })
                                )
                                ->itemLabel(function (array $state): ?HtmlString {
                                    $barcodes = $state['barcodes'] ?? [];
                                    $productHtml = badge(e($state['product_name'] ?? __('app.unknown_product')));

                                    if (empty($barcodes)) {
                                        return new HtmlString("<div class='flex items-center'>$productHtml</div>");
                                    }

                                    $badgesHtml = collect($barcodes)->map(function ($barcode) {
                                        return badge(e($barcode));

                                    })->implode(' ');

                                    return new HtmlString("<div class='flex items-center'>$productHtml<span class='text-sm text-gray-500' style='margin-inline-end: 0.5rem;'>".__('purchase_return.barcode').":</span>{$badgesHtml}</div>");
                                })
                                ->schema([
                                    Hidden::make('original_item_id')->required(),
                                    Hidden::make('product_variant_id')->required(),
                                    Hidden::make('max_returnable')->dehydrated(false),
                                    Hidden::make('unit_cost')->required(),
                                    Hidden::make('unit_discount_amount')->default(0),
                                    Hidden::make('unit_prorated_global_discount')->default(0),

                                    TextInput::make('quantity')
                                        ->label(__('purchase_return.quantity'))
                                        ->numeric()
                                        ->required()
                                        ->helperText(__('sale_return.qty_tooltip'))
                                        ->hintIcon('heroicon-m-information-circle', tooltip: __('purchase_return.quantity_tooltip'))
                                        ->hint(fn (Get $get) => __('purchase_return.max_suffix').' '.$get('max_returnable'))
                                        ->maxValue(fn (Get $get) => (float) $get('max_returnable'))
                                        ->extraInputAttributes(fn (Get $get) => [
                                            'oninvalid' => "this.setCustomValidity('".__('purchase_return.exceeds_returnable_quantity', ['max' => $get('max_returnable')])."')",
                                            'oninput' => "this.setCustomValidity('')", // Clears the error when they start typing again
                                        ])
                                        ->rules(['min:0.001'])
                                        ->rule(static fn (Get $get): \Closure => UnitOfMeasureService::make()->quantityRuleForVariant($get('product_variant_id') ? (int) $get('product_variant_id') : null))
                                        ->step(static fn (Get $get): string => UnitOfMeasureService::make()->quantityStepForVariant($get('product_variant_id') ? (int) $get('product_variant_id') : null))
                                        ->live(debounce: 1000)
                                        ->afterStateUpdated(function (Get $get, Set $set, $state) {
                                            $max = (float) $get('max_returnable');
                                            if ((float) $state > $max) {
                                                $set('quantity', $max);
                                                Notification::make()->warning()->title(__('purchase_return.quantity_adjusted'))->send();
                                            }
                                            self::recalculateLine($get, $set);

                                            static::calcTotalAmount($get, $set, '../../');
                                        })
                                        ->columnSpan(2),

                                    TextInput::make('effective_unit_refund')
                                        ->label(__('purchase_return.effective_unit_refund'))
                                        ->numeric()
                                        ->disabled(fn () => ! $user?->can('override_purchase_return_unit_cost'))
                                        ->dehydrated()
                                        ->required()
                                        ->live(debounce: 1000)
                                        ->afterStateUpdated(function (Get $get, Set $set) {
                                            self::recalculateLine($get, $set);
                                            static::calcTotalAmount($get, $set, '../../');
                                        })
                                        ->helperText(function (Get $get) {
                                            return __('purchase_return.pricing_breakdown', [
                                                'price' => number_format($unit_cost = (float) $get('unit_cost'), 2),
                                                'unit_disc' => number_format($unit_discount_amount = (float) $get('unit_discount_amount'), 2),
                                                'global_disc' => number_format($unit_prorated_global_discount = (float) $get('unit_prorated_global_discount'), 2),
                                                'net' => number_format($unit_cost - $unit_discount_amount - $unit_prorated_global_discount, 2),
                                            ]);
                                        })
                                        ->prefix($user->company->currency_symbol ?? 'ج.م')
                                        ->columnSpan(5),

                                    TextInput::make('subtotal')
                                        ->label(__('purchase_return.item_refund_total'))
                                        ->numeric()
                                        ->disabled()
                                        ->dehydrated()
                                        ->helperText(__('purchase_return.line_total_tooltip'))
                                        ->prefix($user->company->currency_symbol ?? 'ج.م')
                                        ->columnSpan(3),

                                    Textarea::make('notes')
                                        ->label(__('purchase_return.item_notes'))
                                        ->maxLength(255)
                                        ->rows(1)
                                        ->helperText(__('purchase_return.notes_tooltip'))
                                        ->columnSpan(2),

                                ])
                                ->columns(12)
                                ->addable(false)
                                ->reorderable(false)
                                ->cloneable(false)
                                ->defaultItems(0),
                        ]),

                    Section::make(__('app.extra_items'))
                        ->compact()
                        ->icon('heroicon-o-plus-circle')
                        ->columnSpanFull()
                        ->schema([
                            Repeater::make('extraItems')
                                ->compact()
                                ->relationship('extraItems')
                                ->addActionLabel(__('app.add_more'))
                                ->hiddenLabel()
                                ->defaultItems(0)
                                ->itemLabel(fn (array $state) => $state['name'] ?? '')
                                ->schema([
                                    Select::make('invoice_extra_item_preset_id')
                                        ->label(__('app.preset'))
                                        ->helperText(__('purchase_invoice.preset_helper'))
                                        ->dehydrated(false)
                                        ->live()
                                        ->searchable()
                                        ->options(static function (Get $get): array {
                                            $storeId = $get('../../store_id');

                                            if (! $storeId) {
                                                return [];
                                            }

                                            return InvoiceExtraItemPreset::query()
                                                ->forPurchaseReturn()
                                                ->effectivelyActive()
                                                ->filterByStore((int) $storeId)
                                                ->pluck('name', 'id')
                                                ->all();
                                        })
                                        ->afterStateUpdated(function ($state, Get $get, Set $set) {
                                            $preset = InvoiceExtraItemPreset::query()->find((int) $state);
                                            if ($preset) {
                                                $set('name', $preset->name);
                                                $set('action_type', $preset->action_type);
                                                $set('amount', $preset->amount);
                                            }
                                            static::calcTotalAmount($get, $set, '../../');
                                        }),
                                    TextInput::make('name')
                                        ->label(__('app.name'))
                                        ->helperText(__('purchase_invoice.extra_name_tooltip'))
                                        ->required(),
                                    Select::make('action_type')
                                        ->label(__('extra_item.action_type'))
                                        ->options(ExtraItemActionType::class)
                                        ->helperText(__('purchase_invoice.extra_type_tooltip'))
                                        ->required()
                                        ->live()
                                        ->afterStateUpdated(function (Get $get, Set $set) {
                                            static::calcTotalAmount($get, $set, '../../');
                                        }),
                                    TextInput::make('amount')
                                        ->label(__('app.amount'))
                                        ->helperText(__('purchase_invoice.extra_amount_tooltip'))
                                        ->prefix($user->company->currency_symbol ?? 'ج.م')
                                        ->numeric()
                                        ->minValue(0)
                                        ->required()
                                        ->live(debounce: 1000)
                                        ->afterStateUpdated(function (Get $get, Set $set) {
                                            static::calcTotalAmount($get, $set, '../../');
                                        }),
                                    Textarea::make('notes')
                                        ->label(__('app.notes'))
                                        ->helperText(__('purchase_invoice.extra_notes_tooltip'))
                                        ->rows(1)
                                        ->maxLength(255),
                                ])
                                ->deleteAction(
                                    fn (Action $action) => $action->after(fn (Get $get, Set $set) => static::calcTotalAmount($get, $set))
                                )
                                ->columns(5),
                        ]),

                    Section::make(__('app.summary'))
                        ->compact()
                        ->icon('heroicon-o-calculator')
                        ->columnSpanFull()
                        ->schema([
                            TextInput::make('subtotal')
                                ->label(__('app.items_refund_total'))
                                ->helperText(__('purchase_return.items_refund_helper'))
                                ->disabled()
                                ->dehydrated()
                                ->minValue(0)
                                ->prefix($user->company->currency_symbol ?? 'ج.م'),
                            TextInput::make('extra_items_total')
                                ->label(__('app.extra_items_total'))
                                ->helperText(__('purchase_invoice.extra_items_helper'))
                                ->disabled()
                                ->dehydrated()
                                ->prefix($user->company->currency_symbol ?? 'ج.م'),
                            TextInput::make('total_amount')
                                ->label(__('purchase_return.grand_total'))
                                ->helperText(__('purchase_return.total_refund_helper'))
                                ->disabled()
                                ->dehydrated()
                                ->minValue(0)
                                ->extraInputAttributes(['class' => 'text-xl font-bold'])
                                ->prefix($user->company->currency_symbol ?? 'ج.م')
                                ->afterStateHydrated(function (Get $get, Set $set) {
                                    static::calcTotalAmount($get, $set);
                                })
                                ->columnSpan(1),
                        ])
                        ->columns(3),
                ]),
        ]);
    }

    /**
     * Recalculate line_total when qty or unit_cost changes.
     */
    private static function recalculateLine(Get $get, Set $set): void
    {
        $quantity = (float) ($get('quantity') ?? 0);
        $effectiveUnitRefund = (float) ($get('effective_unit_refund') ?? 0);
        $subtotal = round($quantity * $effectiveUnitRefund, 2);

        $set('subtotal', $subtotal);
    }

    public static function getAllInvoiceItemsForReturn(PurchaseInvoice $invoice): array
    {
        $invoice->loadMissing(['items.variant.product', 'items.variant.barcodes']);

        $items = [];
        foreach ($invoice->items as $originalItem) {
            $maxReturnable = $originalItem->getRemainingReturnableQuantity();
            if ($maxReturnable > 0) {
                $barcodes = $originalItem->variant->barcodes->pluck('barcode')->toArray();
                $key = 'item_'.$originalItem->id;
                $refundBreakdown = PurchaseInvoiceService::make()->calculateRefundBreakdown($originalItem);

                $items[$key] = [
                    'original_item_id' => $originalItem->id,
                    'product_variant_id' => $originalItem->product_variant_id,
                    'barcodes' => $barcodes,
                    'product_name' => $originalItem->variant->full_qualified_name,
                    'max_returnable' => $maxReturnable,
                    'quantity' => $maxReturnable,
                    'unit_cost' => (float) $originalItem->unit_cost,
                    'unit_discount_amount' => (float) $originalItem->monetary_unit_discount_amount,
                    'unit_prorated_global_discount' => (float) $refundBreakdown['unit_prorated_global_discount'],
                    'effective_unit_refund' => (float) $refundBreakdown['effective_unit_refund'],
                    'subtotal' => round($maxReturnable * (float) $refundBreakdown['effective_unit_refund'], 2),
                    'notes' => null,
                ];
            }
        }

        return $items;
    }

    /**
     * Format a name-search dropdown option label for an original purchase invoice line item.
     */
    protected static function formatProductSearchOptionLabel(PurchaseInvoiceItem $item): string
    {
        $fullName = badge($item->variant->full_qualified_name);
        $barcodes = $item->variant->getAllBarcodesAsString();
        $barcodeText = $barcodes ? badge($barcodes) : '';
        $max = $item->getRemainingReturnableQuantity();
        $maxLabel = badge(__('purchase_return.max_suffix').$max);

        return "<div class='flex flex-wrap items-center gap-2' dir='auto'>$fullName $barcodeText $maxLabel</div>";
    }

    /**
     * Resolve a scanned product variant against the selected original purchase invoice items and add it to the return.
     */
    protected static function addScannedVariantToReturn(ProductVariant $variant, Get $get, Set $set, mixed $livewire): void
    {
        $invoiceId = $get('original_invoice_id');
        if (blank($invoiceId)) {
            Notification::make()->warning()->title(__('purchase_return.select_original_invoice_first'))->send();
            SoundType::Error->dispatch($livewire);
            $livewire->dispatch('focus-barcode');

            return;
        }

        $matchingItems = PurchaseInvoiceItem::with(['variant.product', 'variant.barcodes'])
            ->where('purchase_invoice_id', $invoiceId)
            ->where('product_variant_id', $variant->id)
            ->get();

        if ($matchingItems->isEmpty()) {
            Notification::make()->warning()->title(__('purchase_return.product_not_in_invoice'))->send();
            SoundType::Error->dispatch($livewire);
            $livewire->dispatch('focus-barcode');

            return;
        }

        $existingOriginalItemIds = collect($get('items') ?? [])
            ->pluck('original_item_id')
            ->filter()
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $candidate = $matchingItems->first(
            static fn (PurchaseInvoiceItem $item): bool => ! in_array((int) $item->id, $existingOriginalItemIds, true)
                && $item->getRemainingReturnableQuantity() > 0
        )
            ?? $matchingItems->first(
                static fn (PurchaseInvoiceItem $item): bool => ! in_array((int) $item->id, $existingOriginalItemIds, true)
            )
            ?? $matchingItems->first();

        static::addOriginalItemToReturn($candidate, $get, $set, $livewire);
    }

    protected static function addOriginalItemToReturn(PurchaseInvoiceItem $originalItem, Get $get, Set $set, $livewire): void
    {
        $maxReturnable = $originalItem->getRemainingReturnableQuantity();
        if ($maxReturnable <= 0) {
            Notification::make()
                ->warning()
                ->title(__('purchase_return.no_remaining_quantity'))
                ->body(__('purchase_return.no_remaining_quantity_body'))
                ->send();
            SoundType::Error->dispatch($livewire);
            $livewire->dispatch('focus-barcode');

            return;
        }

        $items = $get('items') ?? [];
        $key = 'item_'.$originalItem->id;

        // Check for duplicate items in existing lines
        $alreadyExists = collect($items)->contains(
            fn ($item) => ((int) ($item['original_item_id'] ?? 0)) === (int) $originalItem->id
        );

        if ($alreadyExists) {
            Notification::make()->warning()->title(__('purchase_return.item_already_added'))->send();
            SoundType::Error->dispatch($livewire);
            $livewire->dispatch('focus-barcode');

            return;
        }

        $barcodes = $originalItem->variant->barcodes->pluck('barcode')->toArray();
        $fullName = $originalItem->variant->full_qualified_name;
        $refundBreakdown = PurchaseInvoiceService::make()->calculateRefundBreakdown($originalItem);

        $items[$key] = [
            'original_item_id' => $originalItem->id,
            'product_variant_id' => $originalItem->product_variant_id,
            'barcodes' => $barcodes,
            'product_name' => $fullName,
            'quantity' => 1,
            'unit_cost' => (float) $originalItem->unit_cost,
            'unit_discount_amount' => (float) $originalItem->monetary_unit_discount_amount,
            'unit_prorated_global_discount' => (float) $refundBreakdown['unit_prorated_global_discount'],
            'effective_unit_refund' => (float) $refundBreakdown['effective_unit_refund'],
            'subtotal' => round((float) $refundBreakdown['effective_unit_refund'], 2),
            'max_returnable' => $maxReturnable,
            'notes' => null,
        ];

        $set('items', $items);
        static::calcTotalAmount($get, $set);

        Notification::make()
            ->title(__('app.item_added'))
            ->body($fullName)
            ->success()
            ->send();

        SoundType::ScanAdd->dispatch($livewire);
        $livewire->dispatch('focus-barcode');
    }

    private static function calcTotalAmount(Get $get, Set $set, string $prefix = ''): void
    {
        $items = $get($prefix.'items') ?? [];
        $itemsRefundTotal = collect($items)->sum('subtotal');

        $extraItemsTotal = self::calculateExtraItemsTotal($get, $prefix);

        $totalRefundAmount = $itemsRefundTotal + $extraItemsTotal;

        if ($totalRefundAmount < 0) {
            Notification::make()
                ->warning()
                ->title(__('purchase_return.negative_total_warning'))
                ->body(__('purchase_return.deductions_exceed_total_message'))
                ->send();
        }

        $set($prefix.'subtotal', round($itemsRefundTotal, 2));
        $set($prefix.'extra_items_total', round($extraItemsTotal, 2));
        $set($prefix.'total_amount', round($totalRefundAmount, 2));
    }

    public static function calculateExtraItemsTotal(Get $get, string $prefix = ''): float
    {
        $extraItems = $get($prefix.'extraItems') ?? [];
        $total = 0.0;

        foreach ($extraItems as $extraItem) {
            $amount = (float) ($extraItem['amount'] ?? 0);
            $actionType = ExtraItemActionType::toString($extraItem['action_type'] ?? null);

            if ($actionType === ExtraItemActionType::Addition->value) {
                $total += $amount;
            } elseif ($actionType === ExtraItemActionType::Subtraction->value) {
                $total -= $amount;
            }
        }

        return $total;
    }

    /**
     * Clear the original invoice metadata from the form state.
     *
     * This is typically called when the user clears the invoice search input or enters an invalid invoice number,
     * ensuring that no stale data remains.
     *
     * @param  Set  $set  The Filament form state setter.
     */
    private static function clearOriginalInvoiceMetadata(Set $set): void
    {
        self::hydrateOriginalInvoiceMetadata($set, null);
    }

    /**
     * Hydrate the form state with metadata from the selected original purchase invoice.
     *
     * Extracts relevant fields (e.g., vendor_id, store_id, original_invoice_id) from the original
     * PurchaseInvoice model and populates the corresponding form fields.
     *
     * @param  Set  $set  The Filament form state setter.
     * @param  PurchaseInvoice|null  $invoice  The original purchase invoice model, or null to clear metadata.
     */
    protected static function hydrateOriginalInvoiceMetadata(Set $set, ?PurchaseInvoice $invoice): void
    {
        $set('original_invoice_id', $invoice?->id);
        $set('vendor_id', $invoice?->vendor_id);
        $set('store_id', $invoice?->store_id);
    }

    private static function getStoreIDInput(User $user)
    {
        if ($user->isStoreLevel()) {
            return Hidden::make('store_id')
                ->default(fn () => $user->store_id)
                ->disabled()
                ->dehydrated(fn (string $operation): bool => $operation !== 'edit');
        }

        return Select::make('store_id')
            ->label(__('purchase_return.store'))
            ->relationship('store', lang_suffix('name'))
            ->searchable(['name_en', 'name_ar'])
            ->preload()
            ->default(function () {
                // TODO: Refactor this to use a centralized getCachedOriginalInvoice method like SaleReturnInvoiceForm
                $invoiceId = static::getOriginalInvoiceIdFromRequest();
                $invoice = $invoiceId ? PurchaseInvoice::query()->with('store')->returnable()->find($invoiceId) : null;

                return ($invoice && ($invoice->store?->is_active ?? false)) ? $invoice->store_id : null;
            })
            ->required()
            ->disabled()
            ->dehydrated(fn (string $operation): bool => $operation !== 'edit')
            ->helperText(__('purchase_return.store_helper'))
            ->columnSpan(1);
    }

    /**
     * Build the finalize confirmation modal description, appending a warning when
     * returning deactivated product(s)/variant(s).
     *
     * @param  list<string>  $inactiveItemNames
     */
    public static function finalizeModalDescription(
        string $baseDescription,
        array $inactiveItemNames = [],
    ): string | HtmlString {
        $warnings = $inactiveItemNames === []
            ? []
            : [__('purchase_return.finalize_inactive_items_warning', ['items' => implode(', ', $inactiveItemNames)])];

        return ReturnInactiveItemHelper::formatModalDescriptionWithWarnings($baseDescription, $warnings);
    }

    /**
     * Retrieve and validate the 'original_invoice_id' from the current HTTP request query parameters.
     *
     * Used to pre-fill the return form if the user navigates from a specific invoice to create a return.
     *
     * @return int|null The validated original invoice ID, or null if missing/invalid.
     */
    protected static function getOriginalInvoiceIdFromRequest(): ?int
    {
        return request()->integer('original_invoice_id') ?: null;
    }
}
