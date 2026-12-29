<?php

namespace Tests\Feature\Filament;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseReturnStatus;
use App\Enums\Roles;
use App\Filament\Resources\PurchaseInvoices\Pages\CreatePurchaseInvoice;
use App\Filament\Resources\PurchaseInvoices\Pages\EditPurchaseInvoice;
use App\Filament\Resources\PurchaseReturns\Pages\CreatePurchaseReturn;
use App\Filament\Resources\PurchaseReturns\Pages\EditPurchaseReturn;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Vendor;
use App\Services\PurchaseInvoiceService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PurchaseFinalizeValidationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $store;

    private User $admin;

    private Vendor $vendor;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        $this->store = Store::factory()->create(['company_id' => $this->company->id]);

        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->company->id);

        $this->admin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $this->admin->assignRole(Roles::COMPANY_ADMIN->value);

        $this->vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Test Supplier',
            'is_active' => true,
        ]);

        $category = ProductCategory::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $taxClass = TaxClass::factory()->create(['company_id' => $this->company->id, 'rate' => 0]);
        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'category_id' => $category->id,
            'tax_class_id' => $taxClass->id,
        ]);
        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $this->variant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'purchase_price' => 50.00,
        ]);

        $this->actingAs($this->admin);
    }

    public function test_should_finalize_is_locked_on_all_four_purchase_create_and_edit_pages(): void
    {
        $purchaseInvoice = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'invoice_number' => 'PI-LOCK-001',
            'status' => PurchaseInvoiceStatus::Draft,
            'received_at' => now()->toDateString(),
            'created_by' => $this->admin->id,
        ]);

        $finalizedPurchase = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'invoice_number' => 'PI-LOCK-002',
            'status' => PurchaseInvoiceStatus::Finalized,
            'received_at' => now()->toDateString(),
            'created_by' => $this->admin->id,
        ]);

        $purchaseReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'original_invoice_id' => $finalizedPurchase->id,
            'return_number' => 'PR-LOCK-001',
            'return_reason' => 'Damaged',
            'status' => PurchaseReturnStatus::Draft,
            'returned_at' => now()->toDateString(),
            'created_by' => $this->admin->id,
        ]);

        foreach ([
            fn () => Livewire::test(CreatePurchaseInvoice::class)->set('shouldFinalize', true),
            fn () => Livewire::test(EditPurchaseInvoice::class, ['record' => $purchaseInvoice->getKey()])->set('shouldFinalize', true),
            fn () => Livewire::test(CreatePurchaseReturn::class)->set('shouldFinalize', true),
            fn () => Livewire::test(EditPurchaseReturn::class, ['record' => $purchaseReturn->getKey()])->set('shouldFinalize', true),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Expected CannotUpdateLockedPropertyException for shouldFinalize.');
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_purchase_invoice_create_and_edit_validate_before_modal_reset_flag_and_finalize(): void
    {
        $createFinalize = TestAction::make('createAndFinalize')
            ->schemaComponent('form-actions', schema: 'content');
        $editFinalize = TestAction::make('finalize')
            ->schemaComponent('form-actions', schema: 'content');

        // Missing received_at blocks confirmation modal before mounting
        Livewire::test(CreatePurchaseInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'vendor_id' => $this->vendor->id,
                'received_at' => null,
            ])
            ->mountAction($createFinalize)
            ->assertHasFormErrors(['received_at'])
            ->assertNotified(__('app.validation_error'))
            ->assertActionNotMounted($createFinalize)
            ->assertSet('shouldFinalize', false);

        // Halt on empty items resets shouldFinalize so subsequent Save as Draft stays Draft
        $component = Livewire::test(CreatePurchaseInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'vendor_id' => $this->vendor->id,
                'received_at' => now()->toDateString(),
                'items' => [],
            ])
            ->callAction($createFinalize)
            ->assertNotified(__('purchase_invoice.no_items_or_extras'))
            ->assertNotNotified(__('purchase_invoice.finalize_success'))
            ->assertSet('shouldFinalize', false);

        $component
            ->fillForm([
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'quantity' => 5,
                        'unit_cost' => 50.00,
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $draft = PurchaseInvoice::query()->firstOrFail();
        $this->assertSame(PurchaseInvoiceStatus::Draft, $draft->status);

        // Edit page: missing received_at blocks confirmation modal
        Livewire::test(EditPurchaseInvoice::class, ['record' => $draft->getKey()])
            ->fillForm(['received_at' => null])
            ->mountAction($editFinalize)
            ->assertHasFormErrors(['received_at'])
            ->assertNotified(__('app.validation_error'))
            ->assertActionNotMounted($editFinalize)
            ->assertSet('shouldFinalize', false);

        // Edit page: valid finalize succeeds and dispatches single success notification
        Livewire::test(EditPurchaseInvoice::class, ['record' => $draft->getKey()])
            ->callAction($editFinalize)
            ->assertHasNoFormErrors()
            ->assertNotified(__('purchase_invoice.finalize_success'));

        $this->assertSame(PurchaseInvoiceStatus::Finalized, $draft->fresh()->status);
        $this->assertSame(25.0, (float) $this->variant->fresh()->quantity);

        // Create & Finalize happy path
        Livewire::test(CreatePurchaseInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'vendor_id' => $this->vendor->id,
                'received_at' => now()->toDateString(),
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'quantity' => 3,
                        'unit_cost' => 50.00,
                    ],
                ],
            ])
            ->callAction($createFinalize)
            ->assertHasNoFormErrors()
            ->assertNotified(__('purchase_invoice.finalize_success'));

        $this->assertSame(28.0, (float) $this->variant->fresh()->quantity);
    }

    public function test_purchase_return_create_and_edit_validate_before_modal_reset_flag_and_finalize(): void
    {
        $originalInvoice = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'invoice_number' => 'PI-RET-SRC-001',
            'status' => PurchaseInvoiceStatus::Finalized,
            'subtotal' => 500,
            'total_before_tax' => 500,
            'total_tax_amount' => 0,
            'extra_items_total' => 0,
            'total_amount' => 500,
            'received_at' => now()->toDateString(),
            'created_by' => $this->admin->id,
        ]);

        $originalItem = PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $originalInvoice->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 10,
            'unit_cost' => 50,
            'subtotal' => 500,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 500,
        ]);

        $createFinalize = TestAction::make('createAndFinalize')
            ->schemaComponent('form-actions', schema: 'content');
        $editFinalize = TestAction::make('finalize')
            ->schemaComponent('form-actions', schema: 'content');

        // Missing return_reason blocks confirmation modal
        Livewire::test(CreatePurchaseReturn::class)
            ->fillForm([
                'invoice_number_input' => $originalInvoice->invoice_number,
                'return_reason' => null,
            ])
            ->mountAction($createFinalize)
            ->assertHasFormErrors(['return_reason'])
            ->assertNotified(__('app.validation_error'))
            ->assertActionNotMounted($createFinalize)
            ->assertSet('shouldFinalize', false);

        // Halt on empty items resets shouldFinalize so Save as Draft stays Draft
        $component = Livewire::test(CreatePurchaseReturn::class)
            ->fillForm([
                'invoice_number_input' => $originalInvoice->invoice_number,
                'return_reason' => 'Damaged goods',
                'items' => [],
            ])
            ->callAction($createFinalize)
            ->assertNotified(__('purchase_return.no_items_or_extras'))
            ->assertNotNotified(__('purchase_return.finalize_success'))
            ->assertSet('shouldFinalize', false);

        $component
            ->fillForm([
                'items' => [
                    'item1' => [
                        'original_item_id' => $originalItem->id,
                        'product_variant_id' => $this->variant->id,
                        'max_returnable' => 10,
                        'quantity' => 2,
                        'unit_cost' => 50,
                        'unit_discount_amount' => 0,
                        'unit_prorated_global_discount' => 0,
                        'effective_unit_refund' => 50,
                        'subtotal' => 100,
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $draftReturn = PurchaseReturn::query()->firstOrFail();
        $this->assertSame(PurchaseReturnStatus::Draft, $draftReturn->status);

        // Edit page: missing return_reason blocks confirmation modal
        Livewire::test(EditPurchaseReturn::class, ['record' => $draftReturn->getKey()])
            ->fillForm(['return_reason' => ''])
            ->mountAction($editFinalize)
            ->assertHasFormErrors(['return_reason'])
            ->assertNotified(__('app.validation_error'))
            ->assertActionNotMounted($editFinalize)
            ->assertSet('shouldFinalize', false);

        // Edit page: valid finalize succeeds and sends success toast
        Livewire::test(EditPurchaseReturn::class, ['record' => $draftReturn->getKey()])
            ->callAction($editFinalize)
            ->assertHasNoFormErrors()
            ->assertNotified(__('purchase_return.finalize_success'));

        $this->assertSame(PurchaseReturnStatus::Finalized, $draftReturn->fresh()->status);
        $this->assertSame(18.0, (float) $this->variant->fresh()->quantity);

        // Create & Finalize happy path
        Livewire::test(CreatePurchaseReturn::class)
            ->fillForm([
                'invoice_number_input' => $originalInvoice->invoice_number,
                'return_reason' => 'Expired batch',
                'items' => [
                    'item1' => [
                        'original_item_id' => $originalItem->id,
                        'product_variant_id' => $this->variant->id,
                        'max_returnable' => 8,
                        'quantity' => 3,
                        'unit_cost' => 50,
                        'unit_discount_amount' => 0,
                        'unit_prorated_global_discount' => 0,
                        'effective_unit_refund' => 50,
                        'subtotal' => 150,
                    ],
                ],
            ])
            ->callAction($createFinalize)
            ->assertHasNoFormErrors()
            ->assertNotified(__('purchase_return.finalize_success'));

        $this->assertSame(15.0, (float) $this->variant->fresh()->quantity);
    }

    public function test_purchase_create_and_edit_pages_roll_back_and_mask_unexpected_runtime_exceptions(): void
    {
        $secretError = 'SQLSTATE[40001]: secret deadlock on purchase finalize';
        $mock = Mockery::mock(PurchaseInvoiceService::class)->makePartial();
        $mock->shouldReceive('finalize')->andThrow(new RuntimeException($secretError));
        $mock->shouldReceive('finalizeReturn')->andThrow(new RuntimeException($secretError));
        $this->instance(PurchaseInvoiceService::class, $mock);

        Context::flush();
        Log::spy();
        Exceptions::fake();

        $createFinalize = TestAction::make('createAndFinalize')
            ->schemaComponent('form-actions', schema: 'content');

        Livewire::test(CreatePurchaseInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'vendor_id' => $this->vendor->id,
                'received_at' => now()->toDateString(),
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'quantity' => 2,
                        'unit_cost' => 50.00,
                    ],
                ],
            ])
            ->callAction($createFinalize)
            ->assertNotified(__('purchase_invoice.finalize_failed'))
            ->assertSet('shouldFinalize', false);

        // Rolled back completely on Create
        $this->assertSame(0, PurchaseInvoice::query()->count());

        Exceptions::assertReported(RuntimeException::class);
        Log::shouldNotHaveReceived('error');
        $this->assertSame('finalize', Context::get('operation'));
        $this->assertSame(PurchaseInvoice::class, Context::get('document_type'));
        $this->assertSame($this->company->id, Context::get('company_id'));
        $this->assertSame($this->store->id, Context::get('store_id'));
        $this->assertSame($this->admin->id, Context::get('user_id'));
        $this->assertSame(CreatePurchaseInvoice::class, Context::get('origin'));

        // Also test PurchaseReturn Edit unexpected failure logs error and stays Draft
        app()->forgetInstance(PurchaseInvoiceService::class);
        $originalInvoice = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'invoice_number' => 'PI-ERR-001',
            'status' => PurchaseInvoiceStatus::Finalized,
            'received_at' => now()->toDateString(),
            'created_by' => $this->admin->id,
        ]);
        $originalItem = PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $originalInvoice->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 5,
            'unit_cost' => 50,
            'subtotal' => 250,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 250,
        ]);
        $draftReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'original_invoice_id' => $originalInvoice->id,
            'return_number' => 'PR-ERR-001',
            'return_reason' => 'Defect',
            'status' => PurchaseReturnStatus::Draft,
            'returned_at' => now()->toDateString(),
            'created_by' => $this->admin->id,
        ]);
        PurchaseReturnItem::create([
            'purchase_return_id' => $draftReturn->id,
            'original_item_id' => $originalItem->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 1,
            'unit_cost' => 50,
            'subtotal' => 50,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 50,
        ]);

        Context::flush();
        Exceptions::fake();
        $this->instance(PurchaseInvoiceService::class, $mock);
        $editFinalize = TestAction::make('finalize')
            ->schemaComponent('form-actions', schema: 'content');

        Livewire::test(EditPurchaseReturn::class, ['record' => $draftReturn->getKey()])
            ->callAction($editFinalize)
            ->assertNotified(__('purchase_return.finalize_failed'))
            ->assertSet('shouldFinalize', false);

        $this->assertSame(PurchaseReturnStatus::Draft, $draftReturn->fresh()->status);
        Exceptions::assertReported(RuntimeException::class);
        Log::shouldNotHaveReceived('error');
        $this->assertSame('finalize', Context::get('operation'));
        $this->assertSame(PurchaseReturn::class, Context::get('document_type'));
        $this->assertSame($draftReturn->id, Context::get('document_id'));
        $this->assertSame(EditPurchaseReturn::class, Context::get('origin'));
    }
}
