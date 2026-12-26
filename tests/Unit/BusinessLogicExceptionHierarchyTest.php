<?php

namespace Tests\Unit;

use App\Exceptions\BusinessLogicException;
use App\Exceptions\CashShiftException;
use App\Exceptions\DraftInvoiceUnavailableException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\PurchaseInvoiceException;
use App\Exceptions\SaleInvoiceException;
use App\Exceptions\SaleReturnException;
use App\Models\ProductVariant;
use Exception;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class BusinessLogicExceptionHierarchyTest extends TestCase
{
    public function test_business_logic_exception_extends_exception_directly_and_excludes_runtime_and_logic_exceptions(): void
    {
        $exceptions = [
            SaleInvoiceException::noItemsOrExtras(),
            PurchaseInvoiceException::invoiceNoItemsOrExtras(),
            SaleReturnException::noItemsOrExtras(),
            CashShiftException::openShiftRequired(),
            DraftInvoiceUnavailableException::alreadySettled(),
            $this->makeInsufficientStockException(),
        ];

        foreach ($exceptions as $exception) {
            $this->assertInstanceOf(Exception::class, $exception);
            $this->assertInstanceOf(BusinessLogicException::class, $exception);
            $this->assertNotInstanceOf(RuntimeException::class, $exception);
            $this->assertNotInstanceOf(LogicException::class, $exception);
        }
    }

    public function test_conflict_flags_and_structured_context_behave_consistently(): void
    {
        $standard = SaleInvoiceException::noItemsOrExtras();
        $this->assertFalse($standard->isConflict());
        $this->assertSame([], $standard->context());

        $enriched = $standard->withContext(['invoice_id' => 15, 'store_id' => 3]);
        $this->assertSame($standard, $enriched);
        $this->assertSame(['invoice_id' => 15, 'store_id' => 3], $enriched->context());

        // Chaining withContext merges rather than overwriting existing keys unless overwritten
        $enriched->withContext(['invoice_id' => 16, 'extra' => 'yes']);
        $this->assertSame(['invoice_id' => 16, 'store_id' => 3, 'extra' => 'yes'], $enriched->context());

        $conflicts = [
            CashShiftException::alreadyHasOpenShift(),
            CashShiftException::shiftAlreadyClosed(),
            CashShiftException::cannotModifyClosedShift(),
            DraftInvoiceUnavailableException::alreadySettled(),
        ];

        foreach ($conflicts as $conflict) {
            $this->assertTrue($conflict->isConflict(), $conflict::class.' should be marked as conflict.');
        }

        $nonConflicts = [
            CashShiftException::openShiftRequired(),
            CashShiftException::backOfficeOpenShiftRequired(),
            CashShiftException::cashSourceRequiredForOpenShift(),
            DraftInvoiceUnavailableException::notFound(),
        ];

        foreach ($nonConflicts as $nonConflict) {
            $this->assertFalse($nonConflict->isConflict(), $nonConflict::class.' should not be marked as conflict.');
        }
    }

    public function test_insufficient_stock_exception_exposes_title_localized_message_and_context(): void
    {
        $exception = $this->makeInsufficientStockException(variantId: 99, requested: 12.5, available: 4.0);

        $this->assertSame(__('pos.insufficient_stock'), $exception->getTitle());
        $this->assertStringContainsString('12.5', $exception->getMessage());
        $this->assertStringContainsString('4', $exception->getMessage());
        $this->assertSame([
            'variant_id' => 99,
            'requested' => 12.5,
            'available' => 4.0,
        ], $exception->context());
    }

    public function test_sale_and_purchase_domain_exception_factories_provide_localized_titles_messages_and_context(): void
    {
        $saleStoreMismatch = SaleInvoiceException::variantWrongStore(12, 4);
        $this->assertSame(__('sale_invoice.finalize_failed'), $saleStoreMismatch->getTitle());
        $this->assertSame(__('sale_invoice.product_wrong_store'), $saleStoreMismatch->getMessage());
        $this->assertSame(['variant_id' => 12, 'store_id' => 4], $saleStoreMismatch->context());

        $saleMinBreach = SaleInvoiceException::itemBelowMinimum('Sugar 1kg', 45);
        $this->assertSame(__('sale_invoice.recalculate_failed'), $saleMinBreach->getTitle());
        $this->assertSame(__('sale_invoice.item_below_minimum', ['item' => 'Sugar 1kg', 'min' => 45]), $saleMinBreach->getMessage());

        $purchaseStoreMismatch = PurchaseInvoiceException::returnVariantWrongStore(34, 9);
        $this->assertSame(__('purchase_return.finalize_failed'), $purchaseStoreMismatch->getTitle());
        $this->assertSame(__('purchase_return.product_wrong_store'), $purchaseStoreMismatch->getMessage());
        $this->assertSame(['variant_id' => 34, 'store_id' => 9], $purchaseStoreMismatch->context());

        $purchaseExceeded = PurchaseInvoiceException::exceedsReturnableQuantity(7);
        $this->assertSame(__('purchase_return.finalize_failed'), $purchaseExceeded->getTitle());
        $this->assertSame(__('purchase_return.exceeds_returnable_quantity', ['max' => 7]), $purchaseExceeded->getMessage());

        $returnStoreMismatch = SaleReturnException::variantWrongStore(78, 2);
        $this->assertSame(__('sale_return.finalize_failed'), $returnStoreMismatch->getTitle());
        $this->assertSame(__('sale_return.product_wrong_store'), $returnStoreMismatch->getMessage());
        $this->assertSame(['variant_id' => 78, 'store_id' => 2], $returnStoreMismatch->context());
    }

    public function test_domain_exception_factories_use_late_static_binding_for_subclasses(): void
    {
        $cashShiftChild = new class extends CashShiftException {};
        $draftChild = new class extends DraftInvoiceUnavailableException {};
        $saleInvoiceChild = new class extends SaleInvoiceException {};
        $purchaseInvoiceChild = new class extends PurchaseInvoiceException {};
        $saleReturnChild = new class extends SaleReturnException {};

        $this->assertInstanceOf($cashShiftChild::class, $cashShiftChild::alreadyHasOpenShift());
        $this->assertInstanceOf($draftChild::class, $draftChild::alreadySettled());
        $this->assertInstanceOf($saleInvoiceChild::class, $saleInvoiceChild::noItemsOrExtras());
        $this->assertInstanceOf($purchaseInvoiceChild::class, $purchaseInvoiceChild::invoiceNoItemsOrExtras());
        $this->assertInstanceOf($saleReturnChild::class, $saleReturnChild::noItemsOrExtras());
    }

    private function makeInsufficientStockException(
        int $variantId = 10,
        float $requested = 5.0,
        float $available = 1.0,
    ): InsufficientStockException {
        $variant = new ProductVariant;
        $variant->forceFill([
            'id' => $variantId,
            'sku' => 'SKU-'.$variantId,
        ]);

        return new InsufficientStockException($variant, requested: $requested, available: $available);
    }
}
