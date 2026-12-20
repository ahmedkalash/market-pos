<?php

namespace App\Filament\Resources\CashShifts\RelationManagers;

use App\Enums\InvoiceType;
use App\Enums\PaymentMethod;
use App\Enums\SaleInvoiceReturnStatus;
use App\Filament\Resources\SaleInvoices\SaleInvoiceResource;
use App\Models\CashShift;
use App\Models\SaleInvoice;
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

class SaleInvoicesRelationManager extends RelationManager
{
    protected static string $relationship = 'finalizedSaleInvoices';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('cash_shift.linked_sale_invoices');
    }

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        if (! $ownerRecord instanceof CashShift) {
            return null;
        }

        $count = (int) $ownerRecord->resolvedBreakdown()['invoices_count'];

        return $count > 0 ? (string) $count : null;
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('view_sale_invoice') ?? false;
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
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['customer', 'finalizedBy']))
            ->recordTitleAttribute('invoice_number')
            ->recordActionsColumnLabel(__('app.actions'))
            ->emptyStateHeading(__('cash_shift.no_sale_invoices_yet'))
            ->defaultSort('finalized_at', 'desc')
            ->defaultPaginationPageOption(10)
            ->paginated([10, 25, 50])
            ->columns([
                TextColumn::make('invoice_number')
                    ->label(__('sale_invoice.invoice_number'))
                    ->weight('bold')
                    ->color('primary')
                    ->searchable()
                    ->sortable()
                    ->url(
                        fn (SaleInvoice $record): string => SaleInvoiceResource::getUrl('view', ['record' => $record]),
                        shouldOpenInNewTab: true,
                    ),

                TextColumn::make('customer.name')
                    ->label(__('customer.model_label'))
                    ->searchable()
                    ->placeholder(__('pos.walk_in')),

                TextColumn::make('payment_method')
                    ->label(__('sale_invoice.payment_method'))
                    ->badge()
                    ->sortable(),

                TextColumn::make('return_status')
                    ->label(__('sale_invoice.return_status'))
                    ->badge()
                    ->sortable(),

                TextColumn::make('total_amount')
                    ->label(__('sale_invoice.total_amount'))
                    ->numeric(decimalPlaces: 2, locale: 'en')
                    ->badge()
                    ->color('success')
                    ->prefix($currencySymbol.' ')
                    ->sortable(),

                TextColumn::make('finalizedBy.name')
                    ->label(__('sale_invoice.finalized_by'))
                    ->placeholder('—'),

                TextColumn::make('finalized_at')
                    ->label(__('sale_invoice.finalized_at'))
                    ->dateTime('d-m-Y h:i A')
                    ->placeholder('—')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('payment_method')
                    ->label(__('sale_invoice.payment_method'))
                    ->multiple()
                    ->options(PaymentMethod::class)
                    ->native(false),

                SelectFilter::make('return_status')
                    ->label(__('sale_invoice.return_status'))
                    ->multiple()
                    ->options(SaleInvoiceReturnStatus::class)
                    ->native(false),
            ])
            ->headerActions([])
            ->recordActions([
                ActionGroup::make([
                    Action::make('view')
                        ->label(__('filament-actions::view.single.label'))
                        ->icon(Heroicon::OutlinedEye)
                        ->color('primary')
                        ->url(fn (SaleInvoice $record): string => SaleInvoiceResource::getUrl('view', ['record' => $record]))
                        ->openUrlInNewTab(),

                    Action::make('print_thermal')
                        ->label(__('app.print_receipt'))
                        ->icon(Heroicon::OutlinedPrinter)
                        ->color('gray')
                        ->url(fn (SaleInvoice $record): string => route('invoice.print', [
                            'type' => InvoiceType::SaleInvoice->value,
                            'id' => $record->id,
                            'size' => 'thermal',
                        ]))
                        ->openUrlInNewTab(),
                ]),
            ])
            ->toolbarActions([]);
    }
}
