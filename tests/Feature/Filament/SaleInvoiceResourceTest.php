<?php

namespace Tests\Feature\Filament;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\Roles;
use App\Enums\SaleInvoiceStatus;
use App\Exceptions\CashShiftException;
use App\Filament\Resources\CashShifts\CashShiftResource;
use App\Filament\Resources\PurchaseInvoices\Pages\CreatePurchaseInvoice;
use App\Filament\Resources\SaleInvoices\Pages\CreateSaleInvoice;
use App\Filament\Resources\SaleInvoices\Pages\EditSaleInvoice;
use App\Filament\Resources\SaleInvoices\Pages\ListSaleInvoices;
use App\Filament\Resources\SaleInvoices\Pages\ViewSaleInvoice;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Services\CashShiftService;
use App\Services\SaleInvoiceService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Mockery;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SaleInvoiceResourceTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Store $store;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $company = Company::factory()->create(['is_active' => true]);
        $this->store = Store::factory()->create(['company_id' => $company->id]);

        $this->cashier = User::factory()->create([
            'company_id' => $company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);

        app(CreateDefaultCompanyRolesAction::class)->execute($company);
        app(PermissionRegistrar::class)->setPermissionsTeamId($company->id);

        // Assign Cashier role which has permission to create sale invoices
        $this->cashier->assignRole(Roles::CASHIER->value);

        $category = ProductCategory::factory()->create([
            'company_id' => $company->id,
            'store_id' => $this->store->id,
        ]);

        $taxClass = TaxClass::factory()->create([
            'company_id' => $company->id,
        ]);

        $product = Product::factory()->create([
            'company_id' => $company->id,
            'store_id' => $this->store->id,
            'category_id' => $category->id,
            'tax_class_id' => $taxClass->id,
        ]);

        $uom = UnitOfMeasure::factory()->create([
            'company_id' => $company->id,
            'store_id' => $this->store->id,
        ]);

        $this->variant = ProductVariant::factory()->withStock(100)->create([
            'product_id' => $product->id,
            'uom_id' => $uom->id,
            'retail_price' => 15.00,
            'wholesale_enabled' => true,
            'wholesale_price' => 12.00,
            'wholesale_qty_threshold' => 5.0,
        ]);

        $this->actingAs($this->cashier);
    }

    public function test_cannot_save_invoice_when_wholesale_quantity_below_threshold(): void
    {
        Livewire::test(CreateSaleInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'payment_method' => PaymentMethod::Cash->value,
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'price_type' => PriceType::Wholesale->value,
                        'quantity' => 3,
                        'unit_price' => 12.00,
                    ],
                ],
            ])
            ->call('create')
            ->assertHasFormErrors(['items.item1.quantity']);
    }

    public function test_can_save_invoice_when_wholesale_quantity_equals_or_exceeds_threshold(): void
    {
        Livewire::test(CreateSaleInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'payment_method' => PaymentMethod::Cash->value,
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'price_type' => PriceType::Wholesale->value,
                        'quantity' => 5,
                        'unit_price' => 12.00,
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('sale_invoices', [
            'store_id' => $this->store->id,
            'created_by' => $this->cashier->id,
        ]);
    }

    public function test_four_filament_back_office_finalize_paths_enforce_open_shift_attach_shift_and_log_errors(): void
    {
        $this->store->update(['back_office_require_open_shift' => true]);
        $startingStock = (float) $this->variant->fresh()->quantity;

        // 1. Saving a Draft on CreateSaleInvoice succeeds even when back_office_require_open_shift = true
        Livewire::test(CreateSaleInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'payment_method' => PaymentMethod::Cash->value,
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'price_type' => PriceType::Retail->value,
                        'quantity' => 2,
                        'unit_price' => 15.00,
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $draft = SaleInvoice::query()->firstOrFail();
        $this->assertSame(SaleInvoiceStatus::Draft, $draft->status);
        $this->assertNull($draft->cash_shift_id);

        // 2. All 4 finalize paths BLOCK with rollback + Log::warning when no shift is open
        Log::spy();

        $createFinalizeAction = TestAction::make('createAndFinalize')
            ->schemaComponent('form-actions', schema: 'content');
        $editFinalizeAction = TestAction::make('finalize')
            ->schemaComponent('form-actions', schema: 'content');

        Livewire::test(CreateSaleInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'payment_method' => PaymentMethod::Cash->value,
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'price_type' => PriceType::Retail->value,
                        'quantity' => 1,
                        'unit_price' => 15.00,
                    ],
                ],
            ])
            ->callAction($createFinalizeAction)
            ->assertNotified(__('sale_invoice.finalize_failed'));

        $this->assertSame(1, SaleInvoice::query()->count());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Document operation rejected'
                && ($ctx['operation'] ?? null) === 'finalize'
                && ($ctx['origin'] ?? null) === CreateSaleInvoice::class
                && ($ctx['exception'] ?? null) === CashShiftException::class)
            ->once();

        Livewire::test(EditSaleInvoice::class, ['record' => $draft->getKey()])
            ->callAction($editFinalizeAction)
            ->assertNotified(__('sale_invoice.finalize_failed'));
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Document operation rejected'
                && ($ctx['operation'] ?? null) === 'finalize'
                && ($ctx['origin'] ?? null) === EditSaleInvoice::class
                && ($ctx['exception'] ?? null) === CashShiftException::class)
            ->once();

        Livewire::test(ViewSaleInvoice::class, ['record' => $draft->getKey()])
            ->callAction('finalize')
            ->assertNotified(__('sale_invoice.finalize_failed'));
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Document operation rejected'
                && ($ctx['operation'] ?? null) === 'finalize'
                && ($ctx['origin'] ?? null) === ViewSaleInvoice::class
                && ($ctx['exception'] ?? null) === CashShiftException::class)
            ->once();

        Livewire::test(ListSaleInvoices::class)
            ->callAction(TestAction::make('finalize')->table($draft))
            ->assertNotified(__('sale_invoice.finalize_failed'));
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Document operation rejected'
                && ($ctx['operation'] ?? null) === 'finalize'
                && ($ctx['origin'] ?? null) === ListSaleInvoices::class
                && ($ctx['exception'] ?? null) === CashShiftException::class)
            ->once();

        $this->assertSame(SaleInvoiceStatus::Draft, $draft->fresh()->status);
        $this->assertSame($startingStock, (float) $this->variant->fresh()->quantity);

        // 3. Unexpected Exception attaches structured context, reports once, and hides raw detail
        $mock = Mockery::mock(SaleInvoiceService::class)->makePartial();
        $mock->shouldReceive('finalize')->andThrow(new \Exception('SQLSTATE[40001]: secret deadlock'));
        $this->instance(SaleInvoiceService::class, $mock);

        Context::flush();
        Exceptions::fake();
        Livewire::test(ViewSaleInvoice::class, ['record' => $draft->getKey()])
            ->callAction('finalize')
            ->assertNotified(__('sale_invoice.finalize_failed'));

        Exceptions::assertReported(\Exception::class);
        Log::shouldNotHaveReceived('error');
        $this->assertSame('finalize', Context::get('operation'));
        $this->assertSame($this->cashier->company_id, Context::get('company_id'));
        $this->assertSame($this->store->id, Context::get('store_id'));
        $this->assertSame(SaleInvoice::class, Context::get('document_type'));
        $this->assertSame($draft->id, Context::get('document_id'));
        $this->assertSame($this->cashier->id, Context::get('user_id'));
        $this->assertSame(ViewSaleInvoice::class, Context::get('origin'));

        // Restore real service, open shift -> finalize succeeds & ViewSaleInvoice displays #shift_id
        app()->forgetInstance(SaleInvoiceService::class);
        $shift = CashShiftService::make()->openShift($this->store->id, $this->cashier->id, 100.00);

        Livewire::test(ViewSaleInvoice::class, ['record' => $draft->getKey()])
            ->callAction('finalize')
            ->assertNotified()
            ->assertFormFieldVisible('cash_shift_id')
            ->assertFormSet(['cash_shift_id' => $shift->displayLabel()]);

        $this->assertSame(SaleInvoiceStatus::Finalized, $draft->fresh()->status);
        $this->assertSame($shift->id, $draft->fresh()->cash_shift_id);
        $this->assertSame($startingStock - 2.0, (float) $this->variant->fresh()->quantity);
    }

    public function test_view_sale_invoice_shows_two_way_cash_shift_link_only_with_permission(): void
    {
        $shift = CashShiftService::make()->openShift($this->store->id, $this->cashier->id, 100.00);
        $invoice = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->cashier->company_id,
            'store_id' => $this->store->id,
            'cash_shift_id' => $shift->id,
        ]);

        $expectedShiftUrl = CashShiftResource::getUrl('view', ['record' => $shift->id]);

        // Cashier does not have view_cash_shift -> link hidden
        Livewire::test(ViewSaleInvoice::class, ['record' => $invoice->getKey()])
            ->assertFormFieldVisible('cash_shift_id')
            ->assertDontSee($expectedShiftUrl, escape: false);

        // Manager has view_cash_shift -> link rendered
        $manager = User::factory()->create([
            'company_id' => $this->cashier->company_id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $manager->assignRole(Roles::STORE_MANAGER->value);
        $this->actingAs($manager);

        Livewire::test(ViewSaleInvoice::class, ['record' => $invoice->getKey()])
            ->assertFormFieldVisible('cash_shift_id')
            ->assertFormSet(['cash_shift_id' => $shift->displayLabel()])
            ->assertSee($expectedShiftUrl, escape: false);

        // Finalized invoice with no linked shift displays cash_shift_id placeholder with no link
        $noShiftInvoice = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->cashier->company_id,
            'store_id' => $this->store->id,
            'cash_shift_id' => null,
        ]);

        Livewire::test(ViewSaleInvoice::class, ['record' => $noShiftInvoice->getKey()])
            ->assertFormFieldVisible('cash_shift_id')
            ->assertSee(__('cash_shift.no_linked_shift'))
            ->assertDontSee($expectedShiftUrl, escape: false);

        // Draft invoice keeps cash_shift_id hidden
        $draftInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->cashier->company_id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
            'cash_shift_id' => null,
        ]);

        Livewire::test(ViewSaleInvoice::class, ['record' => $draftInvoice->getKey()])
            ->assertFormFieldHidden('cash_shift_id');

        // SaleInvoicesTable has toggleable cash_shift_id column hidden by default
        Livewire::test(ListSaleInvoices::class)
            ->assertTableColumnExists('cash_shift_id', fn ($column): bool => $column->isToggledHiddenByDefault());
    }

    public function test_create_and_edit_finalize_validate_before_modal_and_reset_should_finalize(): void
    {
        $createFinalizeAction = TestAction::make('createAndFinalize')
            ->schemaComponent('form-actions', schema: 'content');
        $editFinalizeAction = TestAction::make('finalize')
            ->schemaComponent('form-actions', schema: 'content');

        // Create page: missing payment_method fails before confirmation modal opens
        Livewire::test(CreateSaleInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'payment_method' => null,
            ])
            ->mountAction($createFinalizeAction)
            ->assertHasFormErrors(['payment_method'])
            ->assertNotified(__('app.validation_error'))
            ->assertActionNotMounted($createFinalizeAction)
            ->assertSet('shouldFinalize', false);

        // Create page: action halts on empty items -> shouldFinalize resets so subsequent Save as Draft stays Draft
        $component = Livewire::test(CreateSaleInvoice::class)
            ->fillForm([
                'store_id' => $this->store->id,
                'payment_method' => PaymentMethod::Cash->value,
                'items' => [],
            ])
            ->callAction($createFinalizeAction)
            ->assertNotified(__('sale_invoice.no_items_or_extras'))
            ->assertNotNotified(__('sale_invoice.finalize_success'))
            ->assertSet('shouldFinalize', false);

        $component
            ->fillForm([
                'items' => [
                    'item1' => [
                        'product_variant_id' => $this->variant->id,
                        'price_type' => PriceType::Retail->value,
                        'quantity' => 1,
                        'unit_price' => 15.00,
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $draft = SaleInvoice::query()->firstOrFail();
        $this->assertSame(SaleInvoiceStatus::Draft, $draft->status);

        // Edit page: missing payment_method fails before confirmation modal opens
        Livewire::test(EditSaleInvoice::class, ['record' => $draft->getKey()])
            ->fillForm(['payment_method' => null])
            ->mountAction($editFinalizeAction)
            ->assertHasFormErrors(['payment_method'])
            ->assertNotified(__('app.validation_error'))
            ->assertActionNotMounted($editFinalizeAction)
            ->assertSet('shouldFinalize', false);

        // Locked shouldFinalize property cannot be tampered from client on Create or Edit
        foreach ([
            fn () => Livewire::test(CreateSaleInvoice::class)->set('shouldFinalize', true),
            fn () => Livewire::test(EditSaleInvoice::class, ['record' => $draft->getKey()])->set('shouldFinalize', true),
        ] as $tamper) {
            try {
                $tamper();
                $this->fail('Expected CannotUpdateLockedPropertyException for shouldFinalize.');
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_company_admin_scanning_shared_barcode_in_sale_and_purchase_forms_resolves_selected_store_variant(): void
    {
        $company = $this->store->company;

        auth()->logout();
        /** @var User $companyAdmin */
        $companyAdmin = User::factory()->create([
            'company_id' => $company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->assertTrue($companyAdmin->isCompanyLevel());
        app(PermissionRegistrar::class)->setPermissionsTeamId($company->id);
        $companyAdmin->assignRole(Roles::COMPANY_ADMIN->value);

        $this->actingAs($companyAdmin);

        $storeB = Store::factory()->create(['company_id' => $company->id, 'is_active' => true]);
        $categoryB = ProductCategory::factory()->create(['company_id' => $company->id, 'store_id' => $storeB->id]);
        $uomB = UnitOfMeasure::factory()->create(['company_id' => $company->id, 'store_id' => $storeB->id]);
        $productB = Product::factory()->create([
            'company_id' => $company->id,
            'store_id' => $storeB->id,
            'category_id' => $categoryB->id,
            'tax_class_id' => $this->variant->product->tax_class_id,
            'name_en' => 'Shared Pepsi B',
            'name_ar' => 'بيبسي فرع ب',
        ]);
        $variantB = ProductVariant::factory()->withStock(50)->create([
            'company_id' => $company->id,
            'store_id' => $storeB->id,
            'product_id' => $productB->id,
            'uom_id' => $uomB->id,
            'retail_price' => 25.00,
        ]);

        $sharedBarcode = '6281005555551';
        ProductBarcode::create([
            'product_variant_id' => $this->variant->id,
            'barcode' => $sharedBarcode,
        ]);
        ProductBarcode::create([
            'product_variant_id' => $variantB->id,
            'barcode' => $sharedBarcode,
        ]);

        // SaleInvoiceForm: selecting Store B and scanning the shared barcode adds Store B's variant
        $saleComponent = Livewire::test(CreateSaleInvoice::class)
            ->fillForm([
                'store_id' => $storeB->id,
                'barcode_scanner' => $sharedBarcode,
            ])
            ->assertNotified(__('sale_invoice.item_added'));

        $saleItems = $saleComponent->get('data.items');
        $this->assertCount(1, $saleItems);
        $this->assertSame($variantB->id, (int) array_values($saleItems)[0]['product_variant_id']);

        // PurchaseInvoiceForm: selecting Store B and scanning the shared barcode adds Store B's variant
        $purchaseComponent = Livewire::test(CreatePurchaseInvoice::class)
            ->fillForm([
                'store_id' => $storeB->id,
                'barcode_scanner' => $sharedBarcode,
            ])
            ->assertNotified(__('purchase_invoice.item_added'));

        $purchaseItems = $purchaseComponent->get('data.items');
        $this->assertCount(1, $purchaseItems);
        $this->assertSame($variantB->id, (int) array_values($purchaseItems)[0]['product_variant_id']);
    }
}
