<?php

namespace Tests\Feature\Deletion;

use App\Contracts\FinalizableDocument;
use App\Contracts\FinalizableDocumentItem;
use App\Contracts\ImmutableLedgerRecord;
use App\Enums\CashMovementType;
use App\Enums\CashShiftStatus;
use App\Enums\ExtraItemActionType;
use App\Enums\MovementDirection;
use App\Enums\MovementType;
use App\Enums\PaymentMethod;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseReturnStatus;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SaleReturnStatus;
use App\Exceptions\DeletionException;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\Company;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceExtraItem;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnExtraItem;
use App\Models\PurchaseReturnItem;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceExtraItem;
use App\Models\SaleInvoiceItem;
use App\Models\SaleReturnExtraItem;
use App\Models\SaleReturnInvoice;
use App\Models\SaleReturnInvoiceItem;
use App\Models\Store;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Services\SafeDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentImmutabilityTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $store;

    private User $user;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create(['is_active' => true]);
        $this->store = Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);
        $this->user = User::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);

        $uom = UnitOfMeasure::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);
        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);
        $this->variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'quantity' => 50,
        ]);
    }

    public function test_finalized_documents_and_their_items_throw_deletion_exception_on_delete(): void
    {
        // 1. Finalized SaleInvoice + Item + ExtraItem
        $saleInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Finalized,
        ]);
        $saleItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $saleInvoice->id,
            'product_variant_id' => $this->variant->id,
        ]);
        $saleExtraItem = SaleInvoiceExtraItem::create([
            'sale_invoice_id' => $saleInvoice->id,
            'name' => 'Packaging Fee',
            'action_type' => ExtraItemActionType::Addition,
            'amount' => 15.00,
        ]);

        // 2. Finalized SaleReturnInvoice + Item + ExtraItem
        $saleReturn = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $saleInvoice->id,
            'status' => SaleReturnStatus::Finalized,
            'refund_method' => PaymentMethod::Card,
        ]);
        $saleReturnItem = SaleReturnInvoiceItem::factory()->create([
            'sale_return_invoice_id' => $saleReturn->id,
            'original_item_id' => $saleItem->id,
            'product_variant_id' => $this->variant->id,
        ]);
        $saleReturnExtraItem = SaleReturnExtraItem::create([
            'sale_return_invoice_id' => $saleReturn->id,
            'name' => 'Restocking Deduction',
            'action_type' => ExtraItemActionType::Subtraction,
            'amount' => 5.00,
        ]);

        // 3. Finalized PurchaseInvoice + Item + ExtraItem
        $purchaseInvoice = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'invoice_number' => 'PI-FIN-1',
            'status' => PurchaseInvoiceStatus::Finalized,
            'received_at' => now(),
        ]);
        $purchaseItem = PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $purchaseInvoice->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 5,
            'unit_cost' => 10,
            'subtotal' => 50,
            'line_total' => 50,
        ]);
        $purchaseExtraItem = PurchaseInvoiceExtraItem::create([
            'purchase_invoice_id' => $purchaseInvoice->id,
            'name' => 'Freight Charge',
            'action_type' => ExtraItemActionType::Addition,
            'amount' => 25.00,
        ]);

        // 4. Finalized PurchaseReturn + Item + ExtraItem
        $purchaseReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $purchaseInvoice->id,
            'return_number' => 'PR-FIN-1',
            'return_reason' => 'Defective batch',
            'status' => PurchaseReturnStatus::Finalized,
            'returned_at' => now(),
        ]);
        $purchaseReturnItem = PurchaseReturnItem::create([
            'purchase_return_id' => $purchaseReturn->id,
            'product_variant_id' => $this->variant->id,
            'original_item_id' => $purchaseItem->id,
            'quantity' => 2,
            'unit_cost' => 10,
            'effective_unit_refund' => 10,
            'subtotal' => 20,
            'line_total' => 20,
        ]);
        $purchaseReturnExtraItem = PurchaseReturnExtraItem::create([
            'purchase_return_id' => $purchaseReturn->id,
            'name' => 'Return Handling Fee',
            'action_type' => ExtraItemActionType::Subtraction,
            'amount' => 10.00,
        ]);

        $documents = [$saleInvoice, $saleReturn, $purchaseInvoice, $purchaseReturn];
        $items = [
            $saleItem,
            $saleExtraItem,
            $saleReturnItem,
            $saleReturnExtraItem,
            $purchaseItem,
            $purchaseExtraItem,
            $purchaseReturnItem,
            $purchaseReturnExtraItem,
        ];

        foreach ($documents as $document) {
            $this->assertInstanceOf(FinalizableDocument::class, $document);
        }

        foreach ($items as $item) {
            $this->assertInstanceOf(FinalizableDocumentItem::class, $item);
        }

        $service = SafeDeletionService::make();

        foreach ([...$documents, ...$items] as $immutableModel) {
            $check = $service->check($immutableModel);
            $this->assertFalse($check->canDelete, 'Expected check() to block finalized '.$immutableModel::class);
            $this->assertTrue($check->hasBlocker('finalized_document'));

            try {
                $immutableModel->delete();
                $this->fail('Expected DeletionException deleting finalized record '.$immutableModel::class);
            } catch (DeletionException $e) {
                $this->assertSame(__('deletion.cannot_delete_finalized_document'), $e->getMessage());
                $this->assertDatabaseHas($immutableModel->getTable(), ['id' => $immutableModel->id]);
            }
        }
    }

    public function test_immutable_ledger_records_always_block_deletion(): void
    {
        $shift = CashShift::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'user_id' => $this->user->id,
        ]);
        $cashMovement = CashMovement::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'cash_shift_id' => $shift->id,
            'user_id' => $this->user->id,
            'type' => CashMovementType::CashIn,
        ]);
        $invMovement = InventoryMovement::create([
            'company_id' => $this->company->id,
            'variant_id' => $this->variant->id,
            'store_id' => $this->store->id,
            'user_id' => $this->user->id,
            'type' => MovementType::OpeningStock,
            'quantity' => 10,
            'direction' => MovementDirection::In,
            'created_at' => now(),
        ]);

        $service = SafeDeletionService::make();

        foreach ([$shift, $cashMovement, $invMovement] as $ledger) {
            $this->assertInstanceOf(ImmutableLedgerRecord::class, $ledger);
            /** @var CashShift|CashMovement|InventoryMovement $ledger */
            $this->assertFalse($service->check($ledger)->canDelete);

            try {
                $ledger->delete();
                $this->fail('Expected DeletionException deleting ledger '.$ledger::class);
            } catch (DeletionException $e) {
                $this->assertSame(__('deletion.immutable_ledger_record'), $e->getMessage());
                $this->assertDatabaseHas($ledger->getTable(), ['id' => $ledger->id]);
            }
        }

        // Verify PreventsLedgerDeletion does not interfere with CashShift's own booted() saving hook.
        $shift->update([
            'status' => CashShiftStatus::Closed,
            'closed_at' => now(),
        ]);
        $shift->refresh();
        $this->assertSame(CashShiftStatus::Closed, $shift->status);
        $this->assertNull($shift->open_lock);
    }

    public function test_draft_documents_and_their_items_delete_cleanly(): void
    {
        $service = SafeDeletionService::make();

        $draftSale = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        $draftSaleItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $draftSale->id,
            'product_variant_id' => $this->variant->id,
        ]);
        $draftSaleExtraItem = SaleInvoiceExtraItem::create([
            'sale_invoice_id' => $draftSale->id,
            'name' => 'Draft Fee',
            'action_type' => ExtraItemActionType::Addition,
            'amount' => 10.00,
        ]);
        $this->assertTrue($service->check($draftSaleExtraItem)->canDelete);
        $draftSaleExtraItem->delete();
        $draftSaleItem->delete();
        $service->delete($draftSale);
        $this->assertDatabaseMissing('sale_invoices', ['id' => $draftSale->id]);

        $finalOrig = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Finalized,
        ]);
        $draftSaleReturn = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $finalOrig->id,
            'status' => SaleReturnStatus::Draft,
            'refund_method' => PaymentMethod::Card,
        ]);
        $draftSaleReturnExtraItem = SaleReturnExtraItem::create([
            'sale_return_invoice_id' => $draftSaleReturn->id,
            'name' => 'Draft Return Fee',
            'action_type' => ExtraItemActionType::Subtraction,
            'amount' => 5.00,
        ]);
        $this->assertTrue($service->check($draftSaleReturnExtraItem)->canDelete);
        $draftSaleReturnExtraItem->delete();
        $service->delete($draftSaleReturn);
        $this->assertDatabaseMissing('sale_return_invoices', ['id' => $draftSaleReturn->id]);

        $draftPurchase = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'invoice_number' => 'PI-DRAFT-1',
            'status' => PurchaseInvoiceStatus::Draft,
            'received_at' => now(),
        ]);
        $draftPurchaseExtraItem = PurchaseInvoiceExtraItem::create([
            'purchase_invoice_id' => $draftPurchase->id,
            'name' => 'Draft Freight',
            'action_type' => ExtraItemActionType::Addition,
            'amount' => 20.00,
        ]);
        $this->assertTrue($service->check($draftPurchaseExtraItem)->canDelete);
        $draftPurchaseExtraItem->delete();
        $service->delete($draftPurchase);
        $this->assertDatabaseMissing('purchase_invoices', ['id' => $draftPurchase->id]);

        $draftPurchaseReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'return_number' => 'PR-DRAFT-1',
            'return_reason' => 'Draft return',
            'status' => PurchaseReturnStatus::Draft,
            'returned_at' => now(),
        ]);
        $draftPurchaseReturnExtraItem = PurchaseReturnExtraItem::create([
            'purchase_return_id' => $draftPurchaseReturn->id,
            'name' => 'Draft Return Deduction',
            'action_type' => ExtraItemActionType::Subtraction,
            'amount' => 8.00,
        ]);
        $this->assertTrue($service->check($draftPurchaseReturnExtraItem)->canDelete);
        $draftPurchaseReturnExtraItem->delete();
        $service->delete($draftPurchaseReturn);
        $this->assertDatabaseMissing('purchase_returns', ['id' => $draftPurchaseReturn->id]);
    }
}
