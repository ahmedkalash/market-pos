<?php

namespace Tests\Feature\Filament;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\AdjustmentReason;
use App\Enums\DiscountType;
use App\Enums\MovementDirection;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseReturnStatus;
use App\Enums\Roles;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SaleReturnStatus;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\PurchaseInvoiceException;
use App\Exceptions\SaleInvoiceException;
use App\Exceptions\SaleReturnException;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Filament\Resources\PurchaseInvoices\Pages\CreatePurchaseInvoice;
use App\Filament\Resources\PurchaseInvoices\Pages\EditPurchaseInvoice;
use App\Filament\Resources\PurchaseInvoices\Pages\ListPurchaseInvoices;
use App\Filament\Resources\PurchaseInvoices\Pages\ViewPurchaseInvoice;
use App\Filament\Resources\PurchaseReturns\Pages\CreatePurchaseReturn;
use App\Filament\Resources\PurchaseReturns\Pages\EditPurchaseReturn;
use App\Filament\Resources\PurchaseReturns\Pages\ListPurchaseReturns;
use App\Filament\Resources\PurchaseReturns\Pages\ViewPurchaseReturn;
use App\Filament\Resources\SaleInvoices\Pages\CreateSaleInvoice;
use App\Filament\Resources\SaleInvoices\Pages\EditSaleInvoice;
use App\Filament\Resources\SaleInvoices\Pages\ListSaleInvoices;
use App\Filament\Resources\SaleInvoices\Pages\ViewSaleInvoice;
use App\Filament\Resources\SaleReturnInvoices\Pages\CreateSaleReturnInvoice;
use App\Filament\Resources\SaleReturnInvoices\Pages\EditSaleReturnInvoice;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceItem;
use App\Models\SaleReturnInvoice;
use App\Models\SaleReturnInvoiceItem;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Vendor;
use App\Services\PurchaseInvoiceService;
use App\Services\SaleInvoiceService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class InvoiceExceptionRollbackUxTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $store;

    private User $admin;

    private Product $product;

    private ProductVariant $variant;

    private Vendor $vendor;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        $this->store = Store::factory()->create([
            'company_id' => $this->company->id,
            'back_office_require_open_shift' => false,
        ]);

        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->company->id);

        $this->admin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->admin->assignRole(Roles::COMPANY_ADMIN->value);

        $category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $taxClass = TaxClass::factory()->create(['company_id' => $this->company->id, 'rate' => 0]);
        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $this->product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'category_id' => $category->id,
            'tax_class_id' => $taxClass->id,
        ]);

        $this->variant = ProductVariant::factory()->withStock(5)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $this->product->id,
            'uom_id' => $uom->id,
            'retail_price' => 50.00,
            'purchase_price' => 30.00,
        ]);

        $this->vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Primary Vendor',
            'is_active' => true,
        ]);

        $this->customer = Customer::factory()->create([
            'company_id' => $this->company->id,
        ]);

        $this->actingAs($this->admin);
    }

    public function test_create_sale_invoice_rollback_clears_record_prevents_404_on_retry_and_masks_unexpected_errors(): void
    {
        $createFinalize = TestAction::make('createAndFinalize')
            ->schemaComponent('form-actions', schema: 'content');

        Log::spy();
        Exceptions::fake();

        // 1. Fail with real InsufficientStockException (requested 9 > stock 5)
        $component = Livewire::test(CreateSaleInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'payment_method' => PaymentMethod::Cash->value,
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'price_type' => PriceType::Retail->value,
                        'quantity' => 9,
                        'unit_price' => 50.00,
                    ],
                ],
            ])
            ->callAction($createFinalize)
            ->assertNotified(__('sale_invoice.finalize_failed'))
            ->assertSet('shouldFinalize', false)
            ->assertSet('record', null);

        $this->assertSame(0, SaleInvoice::query()->count());
        $this->assertSame(0, SaleInvoiceItem::query()->count());
        $this->assertSame(5.0, (float) $this->variant->fresh()->quantity);

        Exceptions::assertNothingReported();
        Log::shouldNotHaveReceived('error');
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Document operation rejected'
                && ($ctx['operation'] ?? null) === 'finalize'
                && ($ctx['origin'] ?? null) === CreateSaleInvoice::class
                && ($ctx['exception'] ?? null) === InsufficientStockException::class)
            ->once();

        // 2. Immediate retry on the SAME Livewire component succeeds without 404 from rolled-back record ID
        $component
            ->fillForm([
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'price_type' => PriceType::Retail->value,
                        'quantity' => 2,
                        'unit_price' => 50.00,
                    ],
                ],
            ])
            ->callAction($createFinalize)
            ->assertHasNoFormErrors()
            ->assertNotified(__('sale_invoice.finalize_success'));

        $this->assertSame(1, SaleInvoice::query()->count());
        $created = SaleInvoice::query()->firstOrFail();
        $this->assertSame(SaleInvoiceStatus::Finalized, $created->status);
        $this->assertSame(3.0, (float) $this->variant->fresh()->quantity);

        // 3. Unexpected RuntimeException during recalculateTotals masks secret error and rolls back
        $secretError = 'SQLSTATE[40001]: secret sale recalc failure';
        $mock = Mockery::mock(SaleInvoiceService::class)->makePartial();
        $mock->shouldReceive('recalculateTotals')->andThrow(new RuntimeException($secretError));
        $this->instance(SaleInvoiceService::class, $mock);

        session()->forget('filament.notifications');

        Livewire::test(CreateSaleInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'payment_method' => PaymentMethod::Cash->value,
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'price_type' => PriceType::Retail->value,
                        'quantity' => 1,
                        'unit_price' => 50.00,
                    ],
                ],
            ])
            ->call('create')
            ->assertSet('record', null);

        $this->assertSame(1, SaleInvoice::query()->count());
        $notifications = array_values(session()->get('filament.notifications', []));
        $last = end($notifications);
        $this->assertSame(__('sale_invoice.recalculate_failed'), $last['title'] ?? null);
        $this->assertSame(__('app.unexpected_error'), $last['body'] ?? null);
        $this->assertStringNotContainsString($secretError, (string) ($last['body'] ?? ''));
    }

    public function test_edit_sale_invoice_rolls_back_all_item_and_header_edits_when_finalize_rejects_or_throws(): void
    {
        $draft = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'payment_method' => PaymentMethod::Cash,
            'status' => SaleInvoiceStatus::Draft,
            'total_amount' => 50.00,
        ]);
        $item = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $draft->id,
            'product_variant_id' => $this->variant->id,
            'price_type' => PriceType::Retail,
            'quantity' => 1,
            'unit_price' => 50.00,
            'line_total' => 50.00,
        ]);

        $editFinalize = TestAction::make('finalize')
            ->schemaComponent('form-actions', schema: 'content');

        // 1. Edit qty to exceed stock (12 > 5) & change payment method -> must roll back BOTH item and header edits
        Livewire::test(EditSaleInvoice::class, ['record' => $draft->getKey()])
            ->fillForm([
                'payment_method' => PaymentMethod::Card->value,
                'items' => [
                    'item1' => [
                        'id' => $item->id,
                        'product_variant_id' => $this->variant->id,
                        'price_type' => PriceType::Retail->value,
                        'quantity' => 12,
                        'unit_price' => 50.00,
                    ],
                ],
            ])
            ->callAction($editFinalize)
            ->assertNotified(__('sale_invoice.finalize_failed'))
            ->assertSet('shouldFinalize', false);

        $draft->refresh();
        $item->refresh();
        $this->assertSame(SaleInvoiceStatus::Draft, $draft->status);
        $this->assertSame(PaymentMethod::Cash, $draft->payment_method);
        $this->assertSame(50.00, (float) $draft->total_amount);
        $this->assertSame(1.0, (float) $item->quantity);
        $this->assertSame(5.0, (float) $this->variant->fresh()->quantity);

        // 2. Unexpected RuntimeException during Edit finalize also masks message and preserves DB state
        $mock = Mockery::mock(SaleInvoiceService::class)->makePartial();
        $mock->shouldReceive('finalize')->andThrow(new RuntimeException('Secret edit sale DB crash'));
        $this->instance(SaleInvoiceService::class, $mock);

        session()->forget('filament.notifications');

        Livewire::test(EditSaleInvoice::class, ['record' => $draft->getKey()])
            ->fillForm([
                'payment_method' => PaymentMethod::Card->value,
            ])
            ->callAction($editFinalize);

        $notifications = array_values(session()->get('filament.notifications', []));
        $last = end($notifications);
        $this->assertSame(__('sale_invoice.finalize_failed'), $last['title'] ?? null);
        $this->assertSame(__('app.unexpected_error'), $last['body'] ?? null);
        $this->assertSame(SaleInvoiceStatus::Draft, $draft->fresh()->status);
        $this->assertSame(PaymentMethod::Cash, $draft->fresh()->payment_method);
    }

    public function test_sale_return_create_and_edit_pages_roll_back_clear_record_and_mask_unexpected_errors(): void
    {
        $invoice = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $this->customer->id,
        ]);
        $invoiceItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 5,
            'unit_price' => 50,
            'line_total' => 250,
        ]);

        $createFinalize = TestAction::make('createAndFinalize')
            ->schemaComponent('form-actions', schema: 'content');

        Log::spy();
        Exceptions::fake();

        // 1. Mount Create form with max_returnable = 3, then simulate concurrent return eating 2 of 3 units
        $component = Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm([
                'invoice_number_input' => $invoice->invoice_number,
                'store_id' => $this->store->id,
                'refund_method' => PaymentMethod::Card->value,
                'return_reason' => 'Wrong size',
                'items' => [
                    [
                        'original_item_id' => $invoiceItem->id,
                        'product_variant_id' => $this->variant->id,
                        'max_returnable' => 5,
                        'quantity' => 4,
                        'unit_price' => 50,
                        'unit_discount_amount' => 0,
                        'unit_prorated_global_discount' => 0,
                        'effective_unit_refund' => 50,
                        'item_refund_total' => 200,
                    ],
                ],
            ]);

        $concurrentReturn = SaleReturnInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $this->customer->id,
            'original_invoice_id' => $invoice->id,
            'refund_method' => PaymentMethod::Card,
            'total_refund_amount' => 100.00,
        ]);
        SaleReturnInvoiceItem::factory()->create([
            'sale_return_invoice_id' => $concurrentReturn->id,
            'original_item_id' => $invoiceItem->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 2,
            'unit_price' => 50,
            'effective_unit_refund' => 50,
            'item_refund_total' => 100,
        ]);

        // Submitting quantity 2 (when only 1 remains) passes form validation but triggers real SaleReturnException
        $component
            ->callAction($createFinalize)
            ->assertNotified(__('sale_return.finalize_failed'))
            ->assertSet('shouldFinalize', false)
            ->assertSet('record', null);

        $this->assertSame(1, SaleReturnInvoice::query()->count());
        $this->assertSame(1, SaleReturnInvoiceItem::query()->count());
        $this->assertSame(5.0, (float) $this->variant->fresh()->quantity);

        Exceptions::assertNothingReported();
        Log::shouldNotHaveReceived('error');
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Document operation rejected'
                && ($ctx['operation'] ?? null) === 'finalize'
                && ($ctx['origin'] ?? null) === CreateSaleReturnInvoice::class
                && ($ctx['exception'] ?? null) === SaleReturnException::class)
            ->once();

        // 2. Immediate retry with remaining 1 unit on the SAME Create component succeeds cleanly without 404
        $component
            ->fillForm([
                'items' => [
                    [
                        'original_item_id' => $invoiceItem->id,
                        'product_variant_id' => $this->variant->id,
                        'max_returnable' => 3,
                        'quantity' => 1,
                        'unit_price' => 50,
                        'unit_discount_amount' => 0,
                        'unit_prorated_global_discount' => 0,
                        'effective_unit_refund' => 50,
                        'item_refund_total' => 50,
                    ],
                ],
            ])
            ->callAction($createFinalize)
            ->assertHasNoFormErrors()
            ->assertNotified(__('sale_return.finalize_success'));

        $this->assertSame(2, SaleReturnInvoice::query()->count());
        $created = SaleReturnInvoice::query()->whereKeyNot($concurrentReturn->id)->firstOrFail();
        $this->assertSame(SaleReturnStatus::Finalized, $created->status);
        $this->assertSame(6.0, (float) $this->variant->fresh()->quantity);

        // 3. Edit page rollback + unexpected RuntimeException masking on SaleReturnInvoice
        $draftReturn = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $this->customer->id,
            'original_invoice_id' => $invoice->id,
            'status' => SaleReturnStatus::Draft,
            'refund_method' => PaymentMethod::Card,
            'refund_cash_source' => null,
            'return_reason' => 'Original note',
            'total_refund_amount' => 50.00,
        ]);
        $draftItem = SaleReturnInvoiceItem::factory()->create([
            'sale_return_invoice_id' => $draftReturn->id,
            'original_item_id' => $invoiceItem->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 1,
            'unit_price' => 50,
            'effective_unit_refund' => 50,
            'item_refund_total' => 50,
        ]);

        $mock = Mockery::mock(SaleInvoiceService::class)->makePartial();
        $mock->shouldReceive('finalizeReturn')->andThrow(new RuntimeException('Secret sale return crash'));
        $this->instance(SaleInvoiceService::class, $mock);

        session()->forget('filament.notifications');

        Livewire::test(EditSaleReturnInvoice::class, ['record' => $draftReturn->getKey()])
            ->fillForm(['return_reason' => 'Should be rolled back'])
            ->callAction('finalize')
            ->assertSet('shouldFinalize', false);

        $notifications = array_values(session()->get('filament.notifications', []));
        $last = end($notifications);
        $this->assertSame(__('sale_return.finalize_failed'), $last['title'] ?? null);
        $this->assertSame(__('app.unexpected_error'), $last['body'] ?? null);

        $draftReturn->refresh();
        $this->assertSame(SaleReturnStatus::Draft, $draftReturn->status);
        $this->assertSame('Original note', $draftReturn->return_reason);
        $this->assertSame(1.0, (float) $draftItem->fresh()->quantity);
    }

    public function test_purchase_invoice_and_return_edit_pages_preserve_pre_edit_state_on_finalize_failure(): void
    {
        $purchase = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'invoice_number' => 'PI-FINAL-001',
            'status' => PurchaseInvoiceStatus::Finalized,
            'received_at' => now(),
            'subtotal' => 200,
            'total_amount' => 200,
        ]);
        $origItem = PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $purchase->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 4,
            'unit_cost' => 50,
            'subtotal' => 200,
            'line_total' => 200,
        ]);

        // 1. EditPurchaseReturn: concurrent return consumes 3 of 4 units after form mount -> rollback edits cleanly
        $draftReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'original_invoice_id' => $purchase->id,
            'return_number' => 'PR-DRAFT-001',
            'status' => PurchaseReturnStatus::Draft,
            'returned_at' => now(),
            'return_reason' => 'Initial draft reason',
            'subtotal' => 50,
            'total_amount' => 50,
        ]);
        $draftReturnItem = PurchaseReturnItem::create([
            'purchase_return_id' => $draftReturn->id,
            'original_item_id' => $origItem->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 1,
            'unit_cost' => 50,
            'effective_unit_refund' => 50,
            'subtotal' => 50,
        ]);

        $editFinalize = TestAction::make('finalize')
            ->schemaComponent('form-actions', schema: 'content');

        Log::spy();

        $component = Livewire::test(EditPurchaseReturn::class, ['record' => $draftReturn->getKey()])
            ->fillForm([
                'return_reason' => 'Mutated reason before fail',
                'items' => [
                    'item1' => [
                        'id' => $draftReturnItem->id,
                        'original_item_id' => $origItem->id,
                        'product_variant_id' => $this->variant->id,
                        'max_returnable' => 4,
                        'quantity' => 3,
                        'unit_cost' => 50,
                        'unit_discount_amount' => 0,
                        'unit_prorated_global_discount' => 0,
                        'effective_unit_refund' => 50,
                        'subtotal' => 150,
                    ],
                ],
            ]);

        $concurrentPurchaseReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'original_invoice_id' => $purchase->id,
            'return_number' => 'PR-CONC-001',
            'status' => PurchaseReturnStatus::Finalized,
            'returned_at' => now(),
            'return_reason' => 'Concurrent return',
            'subtotal' => 150,
            'total_amount' => 150,
        ]);
        PurchaseReturnItem::create([
            'purchase_return_id' => $concurrentPurchaseReturn->id,
            'original_item_id' => $origItem->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 3,
            'unit_cost' => 50,
            'effective_unit_refund' => 50,
            'subtotal' => 150,
        ]);

        $component
            ->callAction($editFinalize)
            ->assertNotified(__('purchase_return.finalize_failed'))
            ->assertSet('shouldFinalize', false);

        $this->assertSame(PurchaseReturnStatus::Draft, $draftReturn->fresh()->status);
        $this->assertSame('Initial draft reason', $draftReturn->fresh()->return_reason);
        $this->assertSame(1.0, (float) $draftReturnItem->fresh()->quantity);
        $this->assertSame(5.0, (float) $this->variant->fresh()->quantity);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Document operation rejected'
                && ($ctx['operation'] ?? null) === 'finalize'
                && ($ctx['origin'] ?? null) === EditPurchaseReturn::class
                && ($ctx['exception'] ?? null) === PurchaseInvoiceException::class)
            ->once();
        Log::shouldNotHaveReceived('error');

        // 2. EditPurchaseInvoice unexpected RuntimeException preserves pre-edit cost and quantity
        $draftPurchase = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'invoice_number' => 'PI-DRAFT-001',
            'status' => PurchaseInvoiceStatus::Draft,
            'received_at' => now(),
            'subtotal' => 60,
            'total_amount' => 60,
        ]);
        $draftPurchaseItem = PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $draftPurchase->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 2,
            'unit_cost' => 30,
            'subtotal' => 60,
            'line_total' => 60,
        ]);

        $mock = Mockery::mock(PurchaseInvoiceService::class)->makePartial();
        $mock->shouldReceive('finalize')->andThrow(new RuntimeException('Secret purchase edit failure'));
        $this->instance(PurchaseInvoiceService::class, $mock);

        Livewire::test(EditPurchaseInvoice::class, ['record' => $draftPurchase->getKey()])
            ->fillForm([
                'items' => [
                    'item1' => [
                        'id' => $draftPurchaseItem->id,
                        'product_variant_id' => $this->variant->id,
                        'quantity' => 10,
                        'unit_cost' => 99,
                    ],
                ],
            ])
            ->callAction($editFinalize);

        $this->assertSame(PurchaseInvoiceStatus::Draft, $draftPurchase->fresh()->status);
        $this->assertSame(2.0, (float) $draftPurchaseItem->fresh()->quantity);
        $this->assertSame(30.0, (float) $draftPurchaseItem->fresh()->unit_cost);
    }

    public function test_table_and_view_finalize_actions_preserve_draft_and_mask_unexpected_errors(): void
    {
        $draftPurchase = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'invoice_number' => 'PI-DRAFT-TBL',
            'status' => PurchaseInvoiceStatus::Draft,
            'received_at' => now(),
            'subtotal' => 0,
            'total_amount' => 0,
        ]);

        $draftReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'return_number' => 'PR-DRAFT-TBL',
            'status' => PurchaseReturnStatus::Draft,
            'returned_at' => now(),
            'return_reason' => 'Damaged',
            'subtotal' => 0,
            'total_amount' => 0,
        ]);

        $draftSale = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);
        SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $draftSale->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 25,
            'unit_price' => 50,
            'line_total' => 1250,
        ]);

        Log::spy();
        Exceptions::fake();

        // 1. Real BusinessLogicException in Purchase Table/View & Sale Table actions
        Livewire::test(ListPurchaseInvoices::class)
            ->callAction(TestAction::make('finalize')->table($draftPurchase))
            ->assertNotified(__('purchase_invoice.finalize_failed'));

        Livewire::test(ViewPurchaseInvoice::class, ['record' => $draftPurchase->getKey()])
            ->callAction('finalize')
            ->assertNotified(__('purchase_invoice.finalize_failed'));

        Livewire::test(ListPurchaseReturns::class)
            ->callAction(TestAction::make('finalize')->table($draftReturn))
            ->assertNotified(__('purchase_return.finalize_failed'));

        Livewire::test(ViewPurchaseReturn::class, ['record' => $draftReturn->getKey()])
            ->callAction('finalize')
            ->assertNotified(__('purchase_return.finalize_failed'));

        Livewire::test(ListSaleInvoices::class)
            ->callAction(TestAction::make('finalize')->table($draftSale))
            ->assertNotified(__('sale_invoice.finalize_failed'));

        Exceptions::assertNothingReported();
        Log::shouldNotHaveReceived('error');

        // 2. Unexpected RuntimeException in ViewPurchaseInvoice & ViewSaleInvoice masks body
        $mockPurchase = Mockery::mock(PurchaseInvoiceService::class)->makePartial();
        $mockPurchase->shouldReceive('finalize')->andThrow(new RuntimeException('Secret table purchase failure'));
        $this->instance(PurchaseInvoiceService::class, $mockPurchase);

        session()->forget('filament.notifications');
        Livewire::test(ViewPurchaseInvoice::class, ['record' => $draftPurchase->getKey()])
            ->callAction('finalize');

        $notifications = array_values(session()->get('filament.notifications', []));
        $last = end($notifications);
        $this->assertSame(__('purchase_invoice.finalize_failed'), $last['title'] ?? null);
        $this->assertSame(__('app.unexpected_error'), $last['body'] ?? null);

        $mockSale = Mockery::mock(SaleInvoiceService::class)->makePartial();
        $mockSale->shouldReceive('finalize')->andThrow(new RuntimeException('Secret view sale failure'));
        $this->instance(SaleInvoiceService::class, $mockSale);

        session()->forget('filament.notifications');
        Livewire::test(ViewSaleInvoice::class, ['record' => $draftSale->getKey()])
            ->callAction('finalize');

        $notifications = array_values(session()->get('filament.notifications', []));
        $last = end($notifications);
        $this->assertSame(__('sale_invoice.finalize_failed'), $last['title'] ?? null);
        $this->assertSame(__('app.unexpected_error'), $last['body'] ?? null);

        $this->assertSame(PurchaseInvoiceStatus::Draft, $draftPurchase->fresh()->status);
        $this->assertSame(PurchaseReturnStatus::Draft, $draftReturn->fresh()->status);
        $this->assertSame(SaleInvoiceStatus::Draft, $draftSale->fresh()->status);
        $this->assertSame(5.0, (float) $this->variant->fresh()->quantity);
    }

    public function test_variants_relation_manager_adjust_stock_preserves_stock_and_notifies_on_insufficient_stock(): void
    {
        Livewire::test(VariantsRelationManager::class, [
            'ownerRecord' => $this->product,
            'pageClass' => EditProduct::class,
        ])
            ->callAction(TestAction::make('adjustStock')->table($this->variant), [
                'direction' => MovementDirection::Out->value,
                'quantity' => 50,
                'reason' => AdjustmentReason::Damaged->value,
                'notes' => null,
            ])
            ->assertNotified(__('inventory.insufficient_stock'));

        $this->assertSame(5.0, (float) $this->variant->fresh()->quantity);
        $this->assertSame(0, InventoryMovement::query()->where('variant_id', $this->variant->id)->count());
    }

    public function test_create_sale_invoice_recalculate_and_finalize_exceptions_clear_record_and_allow_clean_retry(): void
    {
        $createFinalize = TestAction::make('createAndFinalize')
            ->schemaComponent('form-actions', schema: 'content');

        Log::spy();
        Exceptions::fake();

        // 1. Step 1 (Recalculate) + real BusinessLogicException:
        // Variant is negotiable during form validation, then admin disables negotiation concurrently right before afterCreate().
        $this->variant->update([
            'retail_is_price_negotiable' => true,
            'min_retail_price' => 30.00,
        ]);

        $variant = $this->variant;
        Event::listen('eloquent.created: '.SaleInvoiceItem::class, static function () use ($variant): void {
            $variant->update(['retail_is_price_negotiable' => false]);
        });

        try {
            $component = Livewire::test(CreateSaleInvoice::class)
                ->fillForm([
                    'store_id' => $this->store->id,
                    'payment_method' => PaymentMethod::Cash->value,
                ])
                ->set('data.items', [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'price_type' => PriceType::Retail->value,
                        'quantity' => 1,
                        'unit_price' => 50.00,
                        'line_total_discount' => 0.00,
                        'subtotal' => 50.00,
                        'line_total' => 50.00,
                    ],
                ])
                ->set('data.subtotal_amount', 50.00)
                ->set('data.discount_type', DiscountType::Fixed->value)
                ->set('data.discount_amount', 10.00)
                ->set('data.total_amount', 40.00)
                ->callAction($createFinalize)
                ->assertNotified(__('sale_invoice.recalculate_failed'))
                ->assertSet('shouldFinalize', false)
                ->assertSet('record', null);
        } finally {
            Event::forget('eloquent.created: '.SaleInvoiceItem::class);
        }

        $this->assertSame(0, SaleInvoice::query()->count());
        $this->assertSame(0, SaleInvoiceItem::query()->count());
        Exceptions::assertNothingReported();
        Log::shouldNotHaveReceived('error');
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Document operation rejected'
                && ($ctx['operation'] ?? null) === 'recalculate'
                && ($ctx['origin'] ?? null) === CreateSaleInvoice::class
                && ($ctx['exception'] ?? null) === SaleInvoiceException::class)
            ->once();

        // Retry on the exact same component after removing discount succeeds without 404
        $component
            ->set('data.discount_type', null)
            ->set('data.discount_amount', 0)
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(1, SaleInvoice::query()->count());
        $this->assertSame(SaleInvoiceStatus::Draft, SaleInvoice::query()->firstOrFail()->status);

        // 2. Step 1 (Recalculate) + RuntimeException clears record & retries cleanly after restoring service
        $mock = Mockery::mock(SaleInvoiceService::class)->makePartial();
        $mock->shouldReceive('recalculateTotals')->once()->andThrow(new RuntimeException('Recalc boom'));
        $this->instance(SaleInvoiceService::class, $mock);

        $recalcComponent = Livewire::test(CreateSaleInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'payment_method' => PaymentMethod::Cash->value,
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'price_type' => PriceType::Retail->value,
                        'quantity' => 1,
                        'unit_price' => 50.00,
                    ],
                ],
            ])
            ->call('create')
            ->assertNotified(__('sale_invoice.recalculate_failed'))
            ->assertSet('record', null);

        $this->assertSame(1, SaleInvoice::query()->count());

        app()->forgetInstance(SaleInvoiceService::class);
        $recalcComponent->call('create')->assertHasNoFormErrors();
        $this->assertSame(2, SaleInvoice::query()->count());

        // 3. Step 2 (Finalize) + RuntimeException clears record, rolls back recalculate writes, and retries cleanly
        $finalizeMock = Mockery::mock(SaleInvoiceService::class)->makePartial();
        $finalizeMock->shouldReceive('finalize')->once()->andThrow(new RuntimeException('Finalize boom'));
        $this->instance(SaleInvoiceService::class, $finalizeMock);

        $finalizeComponent = Livewire::test(CreateSaleInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'payment_method' => PaymentMethod::Cash->value,
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'price_type' => PriceType::Retail->value,
                        'quantity' => 1,
                        'unit_price' => 50.00,
                    ],
                ],
            ])
            ->callAction($createFinalize)
            ->assertNotified(__('sale_invoice.finalize_failed'))
            ->assertSet('shouldFinalize', false)
            ->assertSet('record', null);

        $this->assertSame(2, SaleInvoice::query()->count());

        app()->forgetInstance(SaleInvoiceService::class);
        $finalizeComponent
            ->callAction($createFinalize)
            ->assertHasNoFormErrors()
            ->assertNotified(__('sale_invoice.finalize_success'));

        $this->assertSame(3, SaleInvoice::query()->count());
        $this->assertSame(4.0, (float) $this->variant->fresh()->quantity);
    }

    public function test_create_sale_return_invoice_recalculate_and_finalize_runtime_exceptions_clear_record_and_retry(): void
    {
        $invoice = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $this->customer->id,
        ]);
        $invoiceItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 4,
            'unit_price' => 50,
            'line_total' => 200,
        ]);

        $createFinalize = TestAction::make('createAndFinalize')
            ->schemaComponent('form-actions', schema: 'content');

        // 1. Recalculate + RuntimeException clears record and allows same-component retry
        $recalcMock = Mockery::mock(SaleInvoiceService::class)->makePartial();
        $recalcMock->shouldReceive('recalculateReturnTotals')->once()->andThrow(new RuntimeException('Return recalc boom'));
        $this->instance(SaleInvoiceService::class, $recalcMock);

        $recalcComponent = Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm([
                'invoice_number_input' => $invoice->invoice_number,
                'store_id' => $this->store->id,
                'refund_method' => PaymentMethod::Card->value,
                'return_reason' => 'Defect',
                'items' => [
                    [
                        'original_item_id' => $invoiceItem->id,
                        'product_variant_id' => $this->variant->id,
                        'max_returnable' => 4,
                        'quantity' => 1,
                        'unit_price' => 50,
                        'unit_discount_amount' => 0,
                        'unit_prorated_global_discount' => 0,
                        'effective_unit_refund' => 50,
                        'item_refund_total' => 50,
                    ],
                ],
            ])
            ->call('create')
            ->assertNotified(__('sale_return.recalculate_failed'))
            ->assertSet('record', null);

        $this->assertSame(0, SaleReturnInvoice::query()->count());
        $this->assertSame(0, SaleReturnInvoiceItem::query()->count());

        app()->forgetInstance(SaleInvoiceService::class);
        $recalcComponent->call('create')->assertHasNoFormErrors();
        $this->assertSame(1, SaleReturnInvoice::query()->count());

        // 2. Finalize + RuntimeException clears record, rolls back parent & items, and retries cleanly
        $finalizeMock = Mockery::mock(SaleInvoiceService::class)->makePartial();
        $finalizeMock->shouldReceive('finalizeReturn')->once()->andThrow(new RuntimeException('Return finalize boom'));
        $this->instance(SaleInvoiceService::class, $finalizeMock);

        $finalizeComponent = Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm([
                'invoice_number_input' => $invoice->invoice_number,
                'store_id' => $this->store->id,
                'refund_method' => PaymentMethod::Card->value,
                'return_reason' => 'Damaged box',
                'items' => [
                    [
                        'original_item_id' => $invoiceItem->id,
                        'product_variant_id' => $this->variant->id,
                        'max_returnable' => 4,
                        'quantity' => 2,
                        'unit_price' => 50,
                        'unit_discount_amount' => 0,
                        'unit_prorated_global_discount' => 0,
                        'effective_unit_refund' => 50,
                        'item_refund_total' => 100,
                    ],
                ],
            ])
            ->callAction($createFinalize)
            ->assertNotified(__('sale_return.finalize_failed'))
            ->assertSet('shouldFinalize', false)
            ->assertSet('record', null);

        $this->assertSame(1, SaleReturnInvoice::query()->count());
        $this->assertSame(5.0, (float) $this->variant->fresh()->quantity);

        app()->forgetInstance(SaleInvoiceService::class);
        $finalizeComponent
            ->callAction($createFinalize)
            ->assertHasNoFormErrors()
            ->assertNotified(__('sale_return.finalize_success'));

        $this->assertSame(2, SaleReturnInvoice::query()->count());
        $this->assertSame(7.0, (float) $this->variant->fresh()->quantity);
    }

    public function test_create_purchase_invoice_and_create_purchase_return_clear_record_roll_back_and_retry(): void
    {
        $createFinalize = TestAction::make('createAndFinalize')
            ->schemaComponent('form-actions', schema: 'content');

        // === A. CreatePurchaseInvoice ===
        // 1. Recalculate + RuntimeException -> record cleared + clean retry
        $piRecalcMock = Mockery::mock(PurchaseInvoiceService::class)->makePartial();
        $piRecalcMock->shouldReceive('recalculateTotals')->once()->andThrow(new RuntimeException('PI recalc boom'));
        $this->instance(PurchaseInvoiceService::class, $piRecalcMock);

        $piRecalcComponent = Livewire::test(CreatePurchaseInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'vendor_id' => $this->vendor->id,
                'received_at' => now()->toDateString(),
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'quantity' => 2,
                        'unit_cost' => 30.00,
                    ],
                ],
            ])
            ->call('create')
            ->assertNotified(__('purchase_invoice.recalculate_failed'))
            ->assertSet('record', null);

        $this->assertSame(0, PurchaseInvoice::query()->count());
        $this->assertSame(0, PurchaseInvoiceItem::query()->count());

        app()->forgetInstance(PurchaseInvoiceService::class);
        $piRecalcComponent->call('create')->assertHasNoFormErrors();
        $this->assertSame(1, PurchaseInvoice::query()->count());

        // 2. Finalize + BusinessLogicException & RuntimeException -> record cleared + clean retry
        $piBizMock = Mockery::mock(PurchaseInvoiceService::class)->makePartial();
        $piBizMock->shouldReceive('finalize')->once()->andThrow(PurchaseInvoiceException::invoiceVariantWrongStore($this->variant->id, $this->store->id));
        $this->instance(PurchaseInvoiceService::class, $piBizMock);

        $piFinalizeComponent = Livewire::test(CreatePurchaseInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'vendor_id' => $this->vendor->id,
                'received_at' => now()->toDateString(),
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'quantity' => 4,
                        'unit_cost' => 30.00,
                    ],
                ],
            ])
            ->callAction($createFinalize)
            ->assertNotified(__('purchase_invoice.finalize_failed'))
            ->assertSet('shouldFinalize', false)
            ->assertSet('record', null);

        $this->assertSame(1, PurchaseInvoice::query()->count());
        $this->assertSame(5.0, (float) $this->variant->fresh()->quantity);

        $piErrMock = Mockery::mock(PurchaseInvoiceService::class)->makePartial();
        $piErrMock->shouldReceive('finalize')->once()->andThrow(new RuntimeException('PI finalize boom'));
        $this->instance(PurchaseInvoiceService::class, $piErrMock);

        $piFinalizeComponent
            ->callAction($createFinalize)
            ->assertNotified(__('purchase_invoice.finalize_failed'))
            ->assertSet('shouldFinalize', false)
            ->assertSet('record', null);

        $this->assertSame(1, PurchaseInvoice::query()->count());

        app()->forgetInstance(PurchaseInvoiceService::class);
        $piFinalizeComponent
            ->callAction($createFinalize)
            ->assertHasNoFormErrors()
            ->assertNotified(__('purchase_invoice.finalize_success'));

        $this->assertSame(2, PurchaseInvoice::query()->count());
        $this->assertSame(9.0, (float) $this->variant->fresh()->quantity);

        // === B. CreatePurchaseReturn ===
        $finalPurchase = PurchaseInvoice::query()->where('status', PurchaseInvoiceStatus::Finalized)->firstOrFail();
        $origPurchaseItem = $finalPurchase->items()->firstOrFail();

        // 1. Recalculate + RuntimeException -> record cleared + clean retry
        $prRecalcMock = Mockery::mock(PurchaseInvoiceService::class)->makePartial();
        $prRecalcMock->shouldReceive('recalculateReturnTotals')->once()->andThrow(new RuntimeException('PR recalc boom'));
        $this->instance(PurchaseInvoiceService::class, $prRecalcMock);

        $prRecalcComponent = Livewire::test(CreatePurchaseReturn::class)
            ->fillForm([
                'invoice_number_input' => $finalPurchase->invoice_number,
                'return_reason' => 'Damaged shipment',
                'items' => [
                    'item1' => [
                        'original_item_id' => $origPurchaseItem->id,
                        'product_variant_id' => $this->variant->id,
                        'max_returnable' => 4,
                        'quantity' => 1,
                        'unit_cost' => 30.00,
                        'unit_discount_amount' => 0,
                        'unit_prorated_global_discount' => 0,
                        'effective_unit_refund' => 30.00,
                        'subtotal' => 30.00,
                    ],
                ],
            ])
            ->call('create')
            ->assertNotified(__('purchase_return.recalculate_failed'))
            ->assertSet('record', null);

        $this->assertSame(0, PurchaseReturn::query()->count());
        $this->assertSame(0, PurchaseReturnItem::query()->count());

        app()->forgetInstance(PurchaseInvoiceService::class);
        $prRecalcComponent->call('create')->assertHasNoFormErrors();
        $this->assertSame(1, PurchaseReturn::query()->count());

        // 2. Finalize + real BusinessLogicException (concurrent return leaves 2, form asks 3) -> clears record & retries cleanly
        $prFinalizeComponent = Livewire::test(CreatePurchaseReturn::class)
            ->fillForm([
                'invoice_number_input' => $finalPurchase->invoice_number,
                'return_reason' => 'Defective batch',
                'items' => [
                    'item1' => [
                        'original_item_id' => $origPurchaseItem->id,
                        'product_variant_id' => $this->variant->id,
                        'max_returnable' => 4,
                        'quantity' => 3,
                        'unit_cost' => 30.00,
                        'unit_discount_amount' => 0,
                        'unit_prorated_global_discount' => 0,
                        'effective_unit_refund' => 30.00,
                        'subtotal' => 90.00,
                    ],
                ],
            ]);

        $concurrentPr = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'original_invoice_id' => $finalPurchase->id,
            'return_number' => 'PR-CONC-CREATE-1',
            'status' => PurchaseReturnStatus::Finalized,
            'returned_at' => now(),
            'return_reason' => 'Concurrent PR',
            'subtotal' => 60,
            'total_amount' => 60,
        ]);
        PurchaseReturnItem::create([
            'purchase_return_id' => $concurrentPr->id,
            'original_item_id' => $origPurchaseItem->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 2,
            'unit_cost' => 30,
            'unit_discount_amount' => 0,
            'unit_prorated_global_discount' => 0,
            'effective_unit_refund' => 30,
            'subtotal' => 60,
        ]);

        $prFinalizeComponent
            ->callAction($createFinalize)
            ->assertNotified(__('purchase_return.finalize_failed'))
            ->assertSet('shouldFinalize', false)
            ->assertSet('record', null);

        $this->assertSame(2, PurchaseReturn::query()->count());
        $this->assertSame(9.0, (float) $this->variant->fresh()->quantity);

        // 3. Finalize + RuntimeException on CreatePurchaseReturn -> clears record, masks, retries cleanly with qty=1
        $prErrMock = Mockery::mock(PurchaseInvoiceService::class)->makePartial();
        $prErrMock->shouldReceive('finalizeReturn')->once()->andThrow(new RuntimeException('PR finalize boom'));
        $this->instance(PurchaseInvoiceService::class, $prErrMock);

        $prFinalizeComponent
            ->fillForm([
                'items' => [
                    'item1' => [
                        'original_item_id' => $origPurchaseItem->id,
                        'product_variant_id' => $this->variant->id,
                        'max_returnable' => 2,
                        'quantity' => 1,
                        'unit_cost' => 30.00,
                        'unit_discount_amount' => 0,
                        'unit_prorated_global_discount' => 0,
                        'effective_unit_refund' => 30.00,
                        'subtotal' => 30.00,
                    ],
                ],
            ])
            ->callAction($createFinalize)
            ->assertNotified(__('purchase_return.finalize_failed'))
            ->assertSet('shouldFinalize', false)
            ->assertSet('record', null);

        $this->assertSame(2, PurchaseReturn::query()->count());

        app()->forgetInstance(PurchaseInvoiceService::class);
        $prFinalizeComponent
            ->callAction($createFinalize)
            ->assertHasNoFormErrors()
            ->assertNotified(__('purchase_return.finalize_success'));

        $this->assertSame(3, PurchaseReturn::query()->count());
        $this->assertSame(8.0, (float) $this->variant->fresh()->quantity);
    }

    public function test_halt_transaction_rollback_flag_rolls_back_when_enabled_and_commits_when_disabled(): void
    {
        // 1. Rollback ENABLED (HandlesDocumentOperationFailures's Halt::rollBackDatabaseTransaction(true)):
        // Filament inserts the SaleInvoice & SaleInvoiceItem before afterCreate(); Halt(true) rolls BOTH back.
        $rollbackOnPage = new class extends CreateSaleInvoice
        {
            protected function afterCreate(): void
            {
                $this->halt(true);
            }
        };

        Livewire::test($rollbackOnPage::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'payment_method' => PaymentMethod::Cash->value,
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'price_type' => PriceType::Retail->value,
                        'quantity' => 1,
                        'unit_price' => 50.00,
                    ],
                ],
            ])
            ->call('create');

        $this->assertSame(0, SaleInvoice::query()->count());
        $this->assertSame(0, SaleInvoiceItem::query()->count());

        // 2. Rollback DISABLED (Halt::rollBackDatabaseTransaction(false), i.e., bare $this->halt()):
        // Proves why HandlesDocumentOperationFailures MUST pass rollBackDatabaseTransaction(true) — otherwise Filament commits the row!
        $rollbackOffPage = new class extends CreateSaleInvoice
        {
            protected function afterCreate(): void
            {
                $this->halt(false);
            }
        };

        Livewire::test($rollbackOffPage::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'payment_method' => PaymentMethod::Cash->value,
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'price_type' => PriceType::Retail->value,
                        'quantity' => 1,
                        'unit_price' => 50.00,
                    ],
                ],
            ])
            ->call('create');

        $this->assertSame(1, SaleInvoice::query()->count());
        $this->assertSame(1, SaleInvoiceItem::query()->count());
    }
}
