<?php

namespace App\Filament\Schemas\Components;

use App\Contracts\FinalizableDocument;
use App\Models\PurchaseInvoice;
use App\Models\SaleInvoice;
use App\Models\Store;
use App\Models\User;
use Closure;
use Filament\Schemas\Components\Callout;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * Reusable, stateless, Laravel Octane-safe warning callouts for closed/inactive stores.
 *
 * Centralizes icon, color, full-width layout, and context-specific guidance so admins
 * always understand which operations are frozen vs. still allowed when a store is deactivated.
 */
final class StoreClosedCallout
{
    /**
     * Callout for a product belonging to an inactive store.
     */
    public static function forProduct(): Callout
    {
        return self::makeBaseCallout(__('deletion.store_closed_product_title'))
            ->description(__('deletion.store_closed_product_body'))
            ->visible(static fn (?Model $record): bool => $record !== null && ! ($record->store?->is_active ?? true));
    }

    /**
     * Callout for financial documents (invoices & returns) belonging to an inactive store.
     *
     * Tailors both heading and body depending on whether the document is a draft,
     * a finalized invoice (returns disabled), or a finalized return (historical audit only).
     */
    public static function forDocument(): Callout
    {
        return self::makeBaseCallout(static function (?Model $record): string {
            if ($record instanceof FinalizableDocument && $record->isFinalized()) {
                return __('deletion.store_closed_document_finalized_title');
            }

            return __('deletion.store_closed_document_draft_title');
        })
            ->description(static function (?Model $record): string {
                if (! ($record instanceof FinalizableDocument && $record->isFinalized())) {
                    return __('deletion.store_closed_document_draft_body');
                }

                if ($record instanceof SaleInvoice || $record instanceof PurchaseInvoice) {
                    return __('deletion.store_closed_invoice_finalized_body');
                }

                return __('deletion.store_closed_return_finalized_body');
            })
            ->visible(static fn (?Model $record): bool => $record instanceof FinalizableDocument && ! ($record->store?->is_active ?? true));
    }

    /**
     * Callout displayed on EditStore when the store itself is currently deactivated.
     */
    public static function forInactiveStore(): Callout
    {
        return self::makeBaseCallout(__('deletion.store_closed_inactive_store_title'))
            ->description(__('deletion.store_closed_inactive_store_body'))
            ->visible(static fn (?Model $record): bool => $record instanceof Store && ! $record->is_active);
    }

    /**
     * Callout displayed on EditUser when the user's assigned store is currently deactivated.
     */
    public static function forClosedStoreUser(): Callout
    {
        return self::makeBaseCallout(__('deletion.store_closed_user_title'))
            ->description(__('deletion.store_closed_user_body'))
            ->visible(static fn (?Model $record): bool => $record instanceof User && $record->store_id !== null && ! ($record->store?->is_active ?? true));
    }

    private static function makeBaseCallout(string | Closure $heading): Callout
    {
        return Callout::make($heading)
            ->icon(Heroicon::LockClosed)
            ->warning()
            ->columnSpanFull();
    }
}
