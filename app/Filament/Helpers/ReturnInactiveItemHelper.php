<?php

namespace App\Filament\Helpers;

use App\Models\ProductVariant;
use App\Models\PurchaseReturn;
use App\Models\SaleReturnInvoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * Stateless, Octane-safe helper detecting deactivated products/variants on return drafts.
 *
 * Implements the Option A return-warning policy: returns on an active store are never blocked
 * because a product or variant was later deactivated. Instead, this helper returns deduplicated
 * display names so Filament can render inline draft warning callouts and Finalize Return
 * confirmation modal reminders.
 */
final class ReturnInactiveItemHelper
{
    /**
     * Detect deactivated variant/product display names from a persisted return document.
     *
     * Uses `loadMissing('items.variant.product')` to prevent N+1 queries, inspects each item's
     * own variant and parent product active status (store active status is enforced separately),
     * and deduplicates results by variant ID.
     *
     * @param  SaleReturnInvoice|PurchaseReturn  $document  Return document to inspect.
     * @return list<string> Deduplicated `full_qualified_name` values for inactive items.
     */
    public static function inactiveItemNamesForDocument(SaleReturnInvoice | PurchaseReturn $document): array
    {
        $document->loadMissing('items.variant.product');

        return self::collectInactiveVariantNames(
            $document->items->map(static fn ($item) => $item->variant)
        );
    }

    /**
     * Detect deactivated variant/product display names from live Filament repeater state.
     *
     * Skips rows explicitly set to a non-positive `quantity` (matching return `afterValidate()`),
     * filters inactive variants/products directly in SQL so active records are not hydrated,
     * and deduplicates results by variant ID.
     *
     * @param  array<array-key, mixed>  $items  Raw Filament repeater state rows.
     * @return list<string> Deduplicated `full_qualified_name` values for inactive items.
     */
    public static function inactiveItemNamesFromFormItems(array $items): array
    {
        $variantIds = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            if (array_key_exists('quantity', $item) && (float) $item['quantity'] <= 0) {
                continue;
            }

            $variantId = (int) ($item['product_variant_id'] ?? 0);

            if ($variantId > 0) {
                $variantIds[$variantId] = $variantId;
            }
        }

        if ($variantIds === []) {
            return [];
        }

        $variants = ProductVariant::query()
            ->whereIn('id', array_values($variantIds))
            ->where(static function (Builder $query): void {
                $query->where('is_active', false)
                    ->orWhereHas('product', static fn (Builder $product): Builder => $product->where('is_active', false));
            })
            ->with('product')
            ->get();

        return self::collectInactiveVariantNames($variants);
    }

    /**
     * Format a finalize confirmation modal description with optional amber warning banners.
     *
     * @param  list<string>  $warnings  Plain warning messages (escaped before HTML rendering).
     */
    public static function formatModalDescriptionWithWarnings(string $baseDescription, array $warnings): string | HtmlString
    {
        if ($warnings === []) {
            return $baseDescription;
        }

        $warningsHtml = collect($warnings)
            ->map(static fn (string $warning): string => '<div style="margin-top: 0.75rem; padding: 0.625rem 0.75rem; border-radius: 0.5rem; border: 1px solid #f59e0b; background-color: rgba(245, 158, 11, 0.12); color: #b45309; font-size: 0.875rem; font-weight: 500; text-align: start;">'
                .'⚠️ '.e($warning)
                .'</div>')
            ->implode('');

        return new HtmlString('<span>'.e($baseDescription).'</span>'.$warningsHtml);
    }

    /**
     * Collect deduplicated display names for inactive variants or variants with inactive products.
     *
     * @param  iterable<mixed>  $variants
     * @return list<string>
     */
    private static function collectInactiveVariantNames(iterable $variants): array
    {
        $names = [];

        foreach ($variants as $variant) {
            if (! $variant instanceof ProductVariant) {
                continue;
            }

            if ($variant->isInactive() || ($variant->product?->isInactive() ?? true)) {
                $names[$variant->id] = $variant->full_qualified_name;
            }
        }

        return array_values($names);
    }
}
