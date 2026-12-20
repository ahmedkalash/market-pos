<?php

namespace App\Filament\Resources\SaleReturnInvoices\Tables;

use App\Enums\CashSource;
use App\Enums\InvoiceType;
use App\Enums\PaymentMethod;
use App\Enums\SaleReturnStatus;
use App\Exceptions\BusinessLogicException;
use App\Filament\Resources\CashShifts\CashShiftResource;
use App\Filament\Resources\SaleReturnInvoices\Schemas\SaleReturnInvoiceForm;
use App\Models\SaleReturnInvoice;
use App\Models\User;
use App\Services\SaleInvoiceService;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SaleReturnInvoicesTable
{
    public static function configure(Table $table): Table
    {
        /** @var User $user */
        $user = Auth::user()->loadMissing('company');
        $currencySymbol = $user->company?->currency_symbol ?? '$';

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['originalInvoice', 'customer', 'createdBy', 'finalizedBy', 'store', 'cashShift.user']))
            ->columns([
                TextColumn::make('return_number')
                    ->label(__('app.return_number'))
                    ->searchable()
                    ->copyable()
                    ->tooltip(__('app.click_to_copy_item'))
                    ->sortable(),
                TextColumn::make('originalInvoice.invoice_number')
                    ->label(__('app.original_invoice_id'))
                    ->searchable()
                    ->copyable()
                    ->tooltip(__('app.click_to_copy_item'))
                    ->sortable(),
                TextColumn::make('customer.name')
                    ->label(__('app.customer'))
                    ->placeholder(__('pos.walk_in'))
                    ->searchable()
                    ->copyable()
                    ->tooltip(__('app.click_to_copy_item'))
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('app.status'))
                    ->badge(),
                TextColumn::make('refund_method')
                    ->label(__('sale_return.refund_method'))
                    ->badge()
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('refund_cash_source')
                    ->label(__('sale_return.refund_cash_source'))
                    ->badge()
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('cash_shift_id')
                    ->label(__('sale_return.cash_shift'))
                    ->formatStateUsing(fn (SaleReturnInvoice $record): ?string => $record->cashShift?->displayLabel())
                    ->badge()
                    ->color('info')
                    ->placeholder('—')
                    ->url(
                        fn (SaleReturnInvoice $record): ?string => filled($record->cash_shift_id) && $user->can('view_cash_shift')
                            ? CashShiftResource::getUrl('view', ['record' => $record->cash_shift_id])
                            : null,
                        shouldOpenInNewTab: true,
                    )
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('total_refund_amount')
                    ->label(__('app.total_refund_amount'))
                    ->numeric(decimalPlaces: 2, locale: 'en')
                    ->prefix($currencySymbol.' ')
                    ->badge()
                    ->color('danger')
                    ->sortable(),
                TextColumn::make('items_refund_total')
                    ->label(__('app.items_refund_total'))
                    ->numeric(decimalPlaces: 2, locale: 'en')
                    ->prefix($currencySymbol.' ')
                    ->badge()
                    ->color('danger')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('extra_items_total')
                    ->label(__('app.extra_items_total'))
                    ->numeric(decimalPlaces: 2, locale: 'en')
                    ->prefix($currencySymbol.' ')
                    ->badge()
                    ->color(fn ($record) => $record->extra_items_total < 0 ? 'danger' : 'success')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('returned_at')
                    ->label(__('app.returned_at'))
                    ->date()
                    ->sortable(),
                TextColumn::make('finalized_at')
                    ->label(__('app.finalized_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('finalizedBy.name')
                    ->label(__('app.finalized_by'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('createdBy.name')
                    ->label(__('app.created_by'))
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(__('app.created_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label(__('app.updated_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filtersLayout(FiltersLayout::Modal)
            ->filtersFormColumns(4)
            ->filters([
                SelectFilter::make('store_id')
                    ->label(__('sale_invoice.store'))
                    ->relationship('store', lang_suffix('name'))
                    ->multiple()
                    ->searchable(['name_en', 'name_ar'])
                    ->preload()
                    ->visible(fn (): bool => $user->isCompanyLevel()),

                Filter::make('return_number')
                    ->schema([
                        TextInput::make('return_number')
                            ->label(__('app.return_number')),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query->when(
                            $data['return_number'],
                            fn (Builder $query, $number): Builder => $query->where('return_number', 'like', "{$number}%"),
                        );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['return_number'] ?? null) {
                            $indicators[] = Indicator::make(__('app.return_number').': '.$data['return_number'])
                                ->removeField('return_number');
                        }

                        return $indicators;
                    }),

                Filter::make('original_invoice_number')
                    ->schema([
                        TextInput::make('invoice_number')
                            ->label(__('app.original_invoice_id')),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query->when(
                            $data['invoice_number'],
                            fn (Builder $query, $number): Builder => $query->whereHas('originalInvoice', fn ($q) => $q->where('invoice_number', 'like', "{$number}%")),
                        );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['invoice_number'] ?? null) {
                            $indicators[] = Indicator::make(__('app.original_invoice_id').': '.$data['invoice_number'])
                                ->removeField('invoice_number');
                        }

                        return $indicators;
                    }),

                SelectFilter::make('customer_id')
                    ->label(__('customer.model_label'))
                    ->relationship('customer', 'name')
                    ->searchable()
                    ->preload(),

                Filter::make('product_barcode')
                    ->schema([
                        TextInput::make('barcode')
                            ->label(__('sale_invoice.product_barcode')),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query->when(
                            $data['barcode'] ?? null,
                            fn (Builder $query, $barcode): Builder => $query
                                ->whereHas('items.variant.barcodes', fn (Builder $barcodeQuery) => $barcodeQuery->where('barcode', $barcode))
                        );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['barcode'] ?? null) {
                            $indicators[] = Indicator::make(__('sale_invoice.product_barcode').': '.$data['barcode'])
                                ->removeField('barcode');
                        }

                        return $indicators;
                    }),

                Filter::make('product_name')
                    ->schema([
                        TextInput::make('name')
                            ->label(__('product.model_label')),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query->when($data['name'] ?? null,
                            fn (Builder $query, $name): Builder => $query->whereHas(
                                'items.variant', fn (Builder $variantQuery) => $variantQuery->where(fn ($q) => $q
                                    ->whereNameLike($name)
                                    ->orWhereHas('product', fn (Builder $productQuery) => $productQuery->whereNameLike($name))
                                )
                            )
                        );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['name'] ?? null) {
                            $indicators[] = Indicator::make(__('product.model_label').': '.$data['name'])
                                ->removeField('name');
                        }

                        return $indicators;
                    }),

                SelectFilter::make('status')
                    ->label(__('app.status'))
                    ->multiple()
                    ->options(SaleReturnStatus::class),

                SelectFilter::make('refund_method')
                    ->label(__('sale_return.refund_method'))
                    ->multiple()
                    ->options(PaymentMethod::class),

                SelectFilter::make('refund_cash_source')
                    ->label(__('sale_return.refund_cash_source'))
                    ->multiple()
                    ->options(CashSource::class)
                    ->native(false),

                SelectFilter::make('created_by')
                    ->label(__('app.created_by'))
                    ->relationship('createdBy', 'name')
                    ->multiple()
                    ->searchable()
                    ->preload(),

                SelectFilter::make('finalized_by')
                    ->label(__('app.finalized_by'))
                    ->relationship('finalizedBy', 'name')
                    ->multiple()
                    ->searchable()
                    ->preload(),

                Filter::make('customer_phone')
                    ->schema([
                        TextInput::make('phone')
                            ->label(__('customer.phone'))
                            ->tel(),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query->when(
                            $data['phone'] ?? null,
                            fn (Builder $query, $phone): Builder => $query->whereHas(
                                'customer', fn (Builder $customerQuery) => $customerQuery->where('phone', 'like', "{$phone}%")
                            )
                        );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['phone'] ?? null) {
                            $indicators[] = Indicator::make(__('customer.phone').': '.$data['phone'])
                                ->removeField('phone');
                        }

                        return $indicators;
                    }),

                Filter::make('total_refund_amount')
                    ->columnSpan(2)
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                TextInput::make('min_amount')
                                    ->label(__('sale_invoice.amount_min'))
                                    ->numeric(),
                                TextInput::make('max_amount')
                                    ->label(__('sale_invoice.amount_max'))
                                    ->numeric(),
                            ]),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['min_amount'],
                                fn (Builder $query, $amount): Builder => $query->where('total_refund_amount', '>=', $amount),
                            )
                            ->when($data['max_amount'],
                                fn (Builder $query, $amount): Builder => $query->where('total_refund_amount', '<=', $amount),
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['min_amount'] ?? null) {
                            $indicators[] = Indicator::make(__('sale_invoice.amount_min').': '.$data['min_amount'])
                                ->removeField('min_amount');
                        }
                        if ($data['max_amount'] ?? null) {
                            $indicators[] = Indicator::make(__('sale_invoice.amount_max').': '.$data['max_amount'])
                                ->removeField('max_amount');
                        }

                        return $indicators;
                    }),

                Filter::make('created_at')
                    ->columnSpan(2)
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                DatePicker::make('created_from')
                                    ->label(__('sale_invoice.created_from'))
                                    ->format('Y-m-d')
                                    ->displayFormat('d/m/Y'),
                                DatePicker::make('created_until')
                                    ->label(__('sale_invoice.created_until'))
                                    ->format('Y-m-d')
                                    ->displayFormat('d/m/Y'),
                            ]),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['created_from'],
                                fn (Builder $query, $date): Builder => $query->whereDate('created_at', '>=', $date),
                            )
                            ->when($data['created_until'],
                                fn (Builder $query, $date): Builder => $query->whereDate('created_at', '<=', $date),
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['created_from'] ?? null) {
                            $indicators[] = Indicator::make(__('sale_invoice.created_from').': '.$data['created_from'])
                                ->removeField('created_from');
                        }
                        if ($data['created_until'] ?? null) {
                            $indicators[] = Indicator::make(__('sale_invoice.created_until').': '.$data['created_until'])
                                ->removeField('created_until');
                        }

                        return $indicators;
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    self::makeFinalizeAction(
                        logContextPrefix: 'Sale Return Table',
                        label: __('sale_invoice.finalize'),
                        modalHeading: __('sale_invoice.finalize'),
                        modalDescription: __('sale_return.finalize_confirmation'),
                        icon: 'heroicon-o-check-circle',
                        successNotificationTitle: __('sale_invoice.finalized_success'),
                    ),
                    ViewAction::make()
                        ->authorize('view_sale_return'),

                    Action::make('print_thermal')
                        ->label(__('app.print_receipt'))
                        ->icon('heroicon-o-receipt-refund')
                        ->color('gray')
                        ->url(fn (SaleReturnInvoice $record): string => route('invoice.print', ['type' => InvoiceType::SaleReturn->value, 'id' => $record->id, 'size' => 'thermal']))
                        ->openUrlInNewTab(),
                    EditAction::make()
                        ->visible(fn ($record) => $record->status === SaleReturnStatus::Draft),
                    DeleteAction::make()
                        ->visible(fn ($record) => $record->status === SaleReturnStatus::Draft),
                ]),
            ])
            ->recordActionsColumnLabel(__('app.actions'))
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * Reusable finalize action shared between the sale return table and detail view,
     * allowing users to resolve missing or conflicting cash sources directly inside the modal.
     */
    public static function makeFinalizeAction(
        string $logContextPrefix,
        string $label,
        string $modalHeading,
        string $modalDescription,
        string $icon,
        string $successNotificationTitle,
        ?Closure $afterFinalize = null,
    ): Action {
        return Action::make('finalize')
            ->label($label)
            ->modalHeading($modalHeading)
            ->modalDescription($modalDescription)
            ->successNotificationTitle($successNotificationTitle)
            ->icon($icon)
            ->color('success')
            ->requiresConfirmation()
            ->authorize('finalize_sale_return')
            ->visible(fn (SaleReturnInvoice $record): bool => ! $record->isFinalized())
            ->schema(function (SaleReturnInvoice $record): array {
                $isCashReturn = $record->refund_method === PaymentMethod::Cash;
                $hasOpenShift = $isCashReturn && SaleReturnInvoiceForm::hasActiveShiftForStore($record->store_id);
                $needsCashSource = $isCashReturn && $record->refund_cash_source === null && $hasOpenShift;
                $canSwitchToSafe = $isCashReturn
                    && $record->refund_cash_source === CashSource::Drawer
                    && ! $hasOpenShift
                    && ! ($record->store?->requiresBackOfficeOpenShift() ?? false);

                return [
                    Select::make('refund_cash_source')
                        ->label(__('sale_return.refund_cash_source'))
                        ->helperText(__('sale_return.refund_cash_source_helper'))
                        ->options(CashSource::class)
                        ->default(CashSource::Drawer->value)
                        ->native(false)
                        ->visible($needsCashSource)
                        ->required($needsCashSource),

                    Toggle::make('switch_to_store_safe')
                        ->label(__('sale_return.switch_to_store_safe'))
                        ->helperText(__('sale_return.switch_to_store_safe_helper'))
                        ->default(false)
                        ->visible($canSwitchToSafe),
                ];
            })
            ->action(function (SaleReturnInvoice $record, array $data) use ($logContextPrefix, $afterFinalize): void {
                try {
                    DB::transaction(function () use ($record, $data): void {
                        if (filled($data['refund_cash_source'] ?? null)) {
                            $record->update(['refund_cash_source' => $data['refund_cash_source']]);
                        } elseif (! empty($data['switch_to_store_safe'])) {
                            $record->update(['refund_cash_source' => CashSource::StoreSafe]);
                        }

                        SaleInvoiceService::make()->finalizeReturn($record, userId: (int) Auth::id());
                    });
                } catch (BusinessLogicException|\RuntimeException $e) {
                    Log::warning("{$logContextPrefix} Finalize Rejected", [
                        'company_id' => $record->company_id,
                        'store_id' => $record->store_id,
                        'return_id' => $record->id,
                        'user_id' => Auth::id(),
                        'exception' => $e::class,
                        'message' => $e->getMessage(),
                    ]);

                    Notification::make()
                        ->title(__('sale_return.finalize_failed'))
                        ->body($e->getMessage())
                        ->danger()
                        ->send();

                    throw (new Halt)->rollBackDatabaseTransaction(true);
                } catch (Throwable $e) {
                    Log::error("{$logContextPrefix} Finalize Failed", [
                        'company_id' => $record->company_id,
                        'store_id' => $record->store_id,
                        'return_id' => $record->id,
                        'user_id' => Auth::id(),
                        'exception' => $e::class,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ]);

                    report($e);

                    Notification::make()
                        ->title(__('sale_return.finalize_failed'))
                        ->body(__('pos.unexpected_error'))
                        ->danger()
                        ->send();

                    throw (new Halt)->rollBackDatabaseTransaction(true);
                }

                if ($afterFinalize) {
                    $afterFinalize($record);
                }
            });
    }
}
