<?php

namespace App\Filament\Resources\CashShifts\RelationManagers;

use App\Enums\CashSource;
use App\Enums\InvoiceType;
use App\Enums\PaymentMethod;
use App\Filament\Resources\SaleInvoices\SaleInvoiceResource;
use App\Filament\Resources\SaleReturnInvoices\SaleReturnInvoiceResource;
use App\Models\CashShift;
use App\Models\SaleReturnInvoice;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class SaleReturnInvoicesRelationManager extends RelationManager
{
    protected static string $relationship = 'finalizedSaleReturns';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('cash_shift.linked_sale_returns');
    }

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        if (! $ownerRecord instanceof CashShift) {
            return null;
        }

        $count = (int) $ownerRecord->resolvedBreakdown()['returns_count'];

        return $count > 0 ? (string) $count : null;
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('view_sale_return') ?? false;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        /** @var User|null $authUser */
        $authUser = Auth::user()?->loadMissing('company');
        $currencySymbol = $authUser?->company?->currency_symbol ?? '$';

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['originalInvoice', 'customer', 'finalizedBy']))
            ->recordTitleAttribute('return_number')
            ->recordActionsColumnLabel(__('app.actions'))
            ->emptyStateHeading(__('cash_shift.no_sale_returns_yet'))
            ->defaultSort('finalized_at', 'desc')
            ->defaultPaginationPageOption(10)
            ->paginated([10, 25, 50])
            ->columns([
                TextColumn::make('return_number')
                    ->label(__('app.return_number'))
                    ->weight('bold')
                    ->color('primary')
                    ->searchable()
                    ->sortable()
                    ->url(
                        fn (SaleReturnInvoice $record): string => SaleReturnInvoiceResource::getUrl('view', ['record' => $record]),
                        shouldOpenInNewTab: true,
                    ),

                TextColumn::make('originalInvoice.invoice_number')
                    ->label(__('app.original_invoice_id'))
                    ->searchable()
                    ->placeholder('—')
                    ->url(
                        fn (SaleReturnInvoice $record): ?string => $record->original_invoice_id && ($authUser?->can('view_sale_invoice') ?? false)
                            ? SaleInvoiceResource::getUrl('view', ['record' => $record->original_invoice_id])
                            : null,
                        shouldOpenInNewTab: true,
                    ),

                TextColumn::make('customer.name')
                    ->label(__('customer.model_label'))
                    ->searchable()
                    ->placeholder(__('pos.walk_in')),

                TextColumn::make('refund_method')
                    ->label(__('sale_return.refund_method'))
                    ->badge()
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('refund_cash_source')
                    ->label(__('sale_return.refund_cash_source'))
                    ->badge()
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('total_refund_amount')
                    ->label(__('app.total_refund_amount'))
                    ->numeric(decimalPlaces: 2, locale: 'en')
                    ->badge()
                    ->color('danger')
                    ->prefix('- '.$currencySymbol.' ')
                    ->sortable(),

                TextColumn::make('finalizedBy.name')
                    ->label(__('app.finalized_by'))
                    ->placeholder('—'),

                TextColumn::make('finalized_at')
                    ->label(__('app.finalized_at'))
                    ->dateTime('d-m-Y h:i A')
                    ->placeholder('—')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('refund_method')
                    ->label(__('sale_return.refund_method'))
                    ->multiple()
                    ->options(PaymentMethod::class)
                    ->native(false),

                SelectFilter::make('refund_cash_source')
                    ->label(__('sale_return.refund_cash_source'))
                    ->multiple()
                    ->options(CashSource::class)
                    ->native(false),
            ])
            ->headerActions([])
            ->recordActions([
                ActionGroup::make([
                    Action::make('view')
                        ->label(__('filament-actions::view.single.label'))
                        ->icon(Heroicon::OutlinedEye)
                        ->color('primary')
                        ->url(fn (SaleReturnInvoice $record): string => SaleReturnInvoiceResource::getUrl('view', ['record' => $record]))
                        ->openUrlInNewTab(),

                    Action::make('print_thermal')
                        ->label(__('app.print_receipt'))
                        ->icon(Heroicon::OutlinedPrinter)
                        ->color('gray')
                        ->url(fn (SaleReturnInvoice $record): string => route('invoice.print', [
                            'type' => InvoiceType::SaleReturn->value,
                            'id' => $record->id,
                            'size' => 'thermal',
                        ]))
                        ->openUrlInNewTab(),
                ]),
            ])
            ->toolbarActions([]);
    }
}
