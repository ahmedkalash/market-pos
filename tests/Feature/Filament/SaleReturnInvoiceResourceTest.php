<?php

namespace Tests\Feature\Filament;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\CashSource;
use App\Enums\InvoiceType;
use App\Enums\PaymentMethod;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseReturnStatus;
use App\Enums\Roles;
use App\Enums\SaleInvoiceReturnStatus;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SaleReturnStatus;
use App\Exceptions\CashShiftException;
use App\Exceptions\SaleReturnException;
use App\Filament\Resources\CashShifts\CashShiftResource;
use App\Filament\Resources\SaleReturnInvoices\Pages\CreateSaleReturnInvoice;
use App\Filament\Resources\SaleReturnInvoices\Pages\EditSaleReturnInvoice;
use App\Filament\Resources\SaleReturnInvoices\Pages\ListSaleReturnInvoices;
use App\Filament\Resources\SaleReturnInvoices\Pages\ViewSaleReturnInvoice;
use App\Filament\Resources\SaleReturnInvoices\Schemas\SaleReturnInvoiceForm;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceItem;
use App\Models\SaleReturnInvoice;
use App\Models\SaleReturnInvoiceItem;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Services\CashShiftService;
use App\Services\SaleInvoiceService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Mockery;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SaleReturnInvoiceResourceTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Company $company;

    protected Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create();
        $this->store = Store::factory()->create(['company_id' => $this->company->id]);
        $this->user = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->company->id);

        $this->user->assignRole(Roles::COMPANY_ADMIN->value);
    }

    public function test_create_sets_return_number_and_created_by(): void
    {
        $this->actingAs($this->user);

        $customer = Customer::factory()->create(['company_id' => $this->company->id]);

        // Given a finalized, returnable sale invoice
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $customer->id,
            'status' => SaleInvoiceStatus::Finalized,
            'return_status' => SaleInvoiceReturnStatus::None,
        ]);

        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $variant = ProductVariant::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
        ]);

        $invoiceItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $variant->id,
            'quantity' => 2,
            'unit_price' => 100,
            'line_total' => 200,
        ]);

        Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm([
                'invoice_number_input' => $invoice->invoice_number,
                'store_id' => $this->store->id,
                'customer_id' => $invoice->customer_id,
                'return_reason' => 'Defective',
                'items' => [
                    [
                        'original_item_id' => $invoiceItem->id,
                        'product_variant_id' => $variant->id,
                        'max_returnable' => 2,
                        'quantity' => 1,
                        'unit_price' => 100,
                        'unit_discount_amount' => 0,
                        'unit_prorated_global_discount' => 0,
                        'effective_unit_refund' => 100,
                        'item_refund_total' => 100,
                        'line_total' => 100,
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();
        $returnInvoice = SaleReturnInvoice::query()->first();

        $this->assertNotNull($returnInvoice);
        $this->assertEquals($this->user->id, $returnInvoice->created_by);
        $this->assertNotNull($returnInvoice->return_number);
    }

    public function test_cannot_create_return_against_draft_invoice(): void
    {
        $this->actingAs($this->user);

        // Given a draft sale invoice
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
            'return_status' => SaleInvoiceReturnStatus::None,
        ]);

        Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm([
                'invoice_number_input' => $invoice->invoice_number,
            ])
            ->assertFormSet([
                'original_invoice_id' => null, // Should not be populated
            ])
            ->assertNotified();
    }

    public function test_cannot_create_return_against_fully_returned_invoice(): void
    {
        $this->actingAs($this->user);

        // Given a fully returned sale invoice
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Finalized,
            'return_status' => SaleInvoiceReturnStatus::FullyReturned,
        ]);

        Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm([
                'invoice_number_input' => $invoice->invoice_number,
            ])
            ->assertFormSet([
                'original_invoice_id' => null, // Should not be populated
            ])
            ->assertNotified();
    }

    public function test_form_auto_fills_refund_method_handles_cash_source_visibility_and_store_switching(): void
    {
        $companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
        ]);
        $companyAdmin->assignRole(Roles::COMPANY_ADMIN->value);
        $this->actingAs($companyAdmin);

        $storeB = Store::factory()->create(['company_id' => $this->company->id]);
        $customer = Customer::factory()->create(['company_id' => $this->company->id]);

        $cardInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $customer->id,
            'status' => SaleInvoiceStatus::Finalized,
            'return_status' => SaleInvoiceReturnStatus::None,
            'payment_method' => PaymentMethod::Card,
        ]);

        $cashInvoiceA = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $customer->id,
            'status' => SaleInvoiceStatus::Finalized,
            'return_status' => SaleInvoiceReturnStatus::None,
            'payment_method' => PaymentMethod::Cash,
        ]);

        $cashInvoiceB = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $storeB->id,
            'customer_id' => $customer->id,
            'status' => SaleInvoiceStatus::Finalized,
            'return_status' => SaleInvoiceReturnStatus::None,
            'payment_method' => PaymentMethod::Cash,
        ]);

        // Open shift in Store A ONLY (no shift in Store B)
        CashShiftService::make()->openShift($this->store->id, $companyAdmin->id, 200.00);

        $component = Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm(['invoice_number_input' => $cardInvoice->invoice_number])
            ->assertFormSet([
                'refund_method' => PaymentMethod::Card,
                'refund_cash_source' => null,
            ]);

        // Switch to Store A Cash invoice -> auto-fills cash + defaults cash source to drawer
        $component->fillForm(['invoice_number_input' => $cashInvoiceA->invoice_number])
            ->assertFormSet([
                'refund_method' => PaymentMethod::Cash,
                'refund_cash_source' => CashSource::Drawer,
            ]);

        // Switch refund_method from cash -> instapay -> clears refund_cash_source (N4)
        $component->fillForm(['refund_method' => PaymentMethod::Instapay->value])
            ->assertFormSet(['refund_cash_source' => null]);

        // Switch to Store B Cash invoice (no open shift in Store B) -> refund_cash_source resets to null
        $component->fillForm(['invoice_number_input' => $cashInvoiceB->invoice_number])
            ->assertFormSet([
                'store_id' => $storeB->id,
                'refund_method' => PaymentMethod::Cash,
                'refund_cash_source' => null,
            ]);
    }

    public function test_historical_view_preserves_cash_source_after_shift_close_and_renders_legacy_null(): void
    {
        $this->actingAs($this->user);

        $shift = CashShiftService::make()->openShift($this->store->id, $this->user->id, 200.00);
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Finalized,
        ]);

        $finalizedReturn = SaleReturnInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'cash_shift_id' => $shift->id,
            'original_invoice_id' => $invoice->id,
            'refund_method' => PaymentMethod::Cash,
            'refund_cash_source' => CashSource::StoreSafe,
            'total_refund_amount' => 100.00,
        ]);

        // Close the shift -> View page must STILL display refund_cash_source and shift id
        CashShiftService::make()->closeShift($shift, $this->user->id, 200.00);

        Livewire::test(ViewSaleReturnInvoice::class, ['record' => $finalizedReturn->getKey()])
            ->assertFormFieldVisible('refund_cash_source')
            ->assertFormFieldVisible('cash_shift_id')
            ->assertFormSet([
                'refund_method' => PaymentMethod::Cash,
                'refund_cash_source' => CashSource::StoreSafe,
                'cash_shift_id' => $shift->displayLabel(),
            ]);

        // Legacy finalized return with null refund_method and null cash_shift_id still shows cash_shift_id field with placeholder
        $legacyReturn = SaleReturnInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $invoice->id,
            'refund_method' => null,
            'refund_cash_source' => null,
            'cash_shift_id' => null,
        ]);

        Livewire::test(ViewSaleReturnInvoice::class, ['record' => $legacyReturn->getKey()])
            ->assertFormFieldHidden('refund_cash_source')
            ->assertFormFieldVisible('cash_shift_id')
            ->assertSee(__('cash_shift.no_linked_shift'));

        // Draft return keeps cash_shift_id hidden
        $draftReturn = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $invoice->id,
            'status' => SaleReturnStatus::Draft,
            'cash_shift_id' => null,
        ]);

        Livewire::test(ViewSaleReturnInvoice::class, ['record' => $draftReturn->getKey()])
            ->assertFormFieldHidden('cash_shift_id');
    }

    public function test_table_displays_refund_method_badge_filters_and_logs_n9_errors_across_all_finalize_entry_points(): void
    {
        $this->actingAs($this->user);

        $customer = Customer::factory()->create(['company_id' => $this->company->id]);
        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);
        $variant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
        ]);
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $customer->id,
            'status' => SaleInvoiceStatus::Finalized,
            'return_status' => SaleInvoiceReturnStatus::None,
        ]);
        $invoiceItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $variant->id,
            'quantity' => 5,
            'unit_price' => 100,
            'line_total' => 500,
        ]);

        $cashDraft = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $customer->id,
            'original_invoice_id' => $invoice->id,
            'status' => SaleReturnStatus::Draft,
            'refund_method' => PaymentMethod::Cash,
            'refund_cash_source' => CashSource::Drawer,
            'total_refund_amount' => 100.00,
        ]);
        SaleReturnInvoiceItem::factory()->create([
            'sale_return_invoice_id' => $cashDraft->id,
            'original_item_id' => $invoiceItem->id,
            'product_variant_id' => $variant->id,
            'quantity' => 1,
            'unit_price' => 100,
            'effective_unit_refund' => 100,
            'item_refund_total' => 100,
        ]);

        $cardReturn = SaleReturnInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $customer->id,
            'original_invoice_id' => $invoice->id,
            'refund_method' => PaymentMethod::Card,
            'total_refund_amount' => 100.00,
        ]);

        $legacyReturn = SaleReturnInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $customer->id,
            'original_invoice_id' => $invoice->id,
            'refund_method' => null,
            'total_refund_amount' => 50.00,
        ]);

        // Table filter by refund_method
        Livewire::test(ListSaleReturnInvoices::class)
            ->assertCanSeeTableRecords([$cashDraft, $cardReturn, $legacyReturn])
            ->filterTable('refund_method', [PaymentMethod::Card->value])
            ->assertCanSeeTableRecords([$cardReturn])
            ->assertCanNotSeeTableRecords([$cashDraft, $legacyReturn]);

        // Real N10 BusinessLogicException inside Table finalize (null cash source with open shift) -> warning log + rollback
        $shift = CashShiftService::make()->openShift($this->store->id, $this->user->id, 200.00);
        $nullSourceDraft = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $customer->id,
            'original_invoice_id' => $invoice->id,
            'status' => SaleReturnStatus::Draft,
            'refund_method' => PaymentMethod::Cash,
            'refund_cash_source' => null,
            'total_refund_amount' => 100.00,
        ]);
        SaleReturnInvoiceItem::factory()->create([
            'sale_return_invoice_id' => $nullSourceDraft->id,
            'original_item_id' => $invoiceItem->id,
            'product_variant_id' => $variant->id,
            'quantity' => 1,
            'unit_price' => 100,
            'effective_unit_refund' => 100,
            'item_refund_total' => 100,
        ]);

        Log::spy();
        Livewire::test(ListSaleReturnInvoices::class)
            ->callAction(TestAction::make('finalize')->table($nullSourceDraft))
            ->assertNotified(__('sale_return.finalize_failed'));
        $this->assertSame(SaleReturnStatus::Draft, $nullSourceDraft->fresh()->status);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Document operation rejected'
                && ($ctx['operation'] ?? null) === 'finalize'
                && ($ctx['origin'] ?? null) === ListSaleReturnInvoices::class
                && ($ctx['exception'] ?? null) === CashShiftException::class)
            ->once();

        CashShiftService::make()->closeShift($shift, $this->user->id, 200.00);

        // Unexpected Throwable inside View finalize -> context attached + reported once + generic message
        $rawException = new \Exception('SQLSTATE[40001]: secret return trace');
        $mock = Mockery::mock(SaleInvoiceService::class)->makePartial();
        $mock->shouldReceive('finalizeReturn')->andThrow($rawException);
        $this->instance(SaleInvoiceService::class, $mock);

        Context::flush();
        Exceptions::fake();

        Livewire::test(ViewSaleReturnInvoice::class, ['record' => $cashDraft->getKey()])
            ->callAction('finalize')
            ->assertNotified(__('sale_return.finalize_failed'));

        Exceptions::assertReported(\Exception::class);
        Log::shouldNotHaveReceived('error');
        $this->assertSame('finalize', Context::get('operation'));
        $this->assertSame($this->company->id, Context::get('company_id'));
        $this->assertSame($this->store->id, Context::get('store_id'));
        $this->assertSame(SaleReturnInvoice::class, Context::get('document_type'));
        $this->assertSame($cashDraft->id, Context::get('document_id'));
        $this->assertSame($this->user->id, Context::get('user_id'));
        $this->assertSame(ViewSaleReturnInvoice::class, Context::get('origin'));

        // SaleReturnException (quantity exceeded) inside Table finalize -> warning log + user message
        $qtyException = SaleReturnException::exceedsReturnableQuantity(10.0, 'Sample Product');
        $qtyMock = Mockery::mock(SaleInvoiceService::class)->makePartial();
        $qtyMock->shouldReceive('finalizeReturn')->andThrow($qtyException);
        $this->instance(SaleInvoiceService::class, $qtyMock);

        Livewire::test(ListSaleReturnInvoices::class)
            ->callAction(TestAction::make('finalize')->table($cashDraft))
            ->assertNotified(__('sale_return.finalize_failed'));
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Document operation rejected'
                && ($ctx['operation'] ?? null) === 'finalize'
                && ($ctx['origin'] ?? null) === ListSaleReturnInvoices::class
                && ($ctx['exception'] ?? null) === SaleReturnException::class
                && ($ctx['message'] ?? null) === $qtyException->getMessage())
            ->once();

        // BusinessLogicException inside Edit & Finalize -> warning log + rollback
        $editMock = Mockery::mock(SaleInvoiceService::class)->makePartial();
        $editMock->shouldReceive('finalizeReturn')->andThrow(CashShiftException::backOfficeOpenShiftRequired());
        $this->instance(SaleInvoiceService::class, $editMock);

        Livewire::test(EditSaleReturnInvoice::class, ['record' => $cashDraft->getKey()])
            ->callAction('finalize')
            ->assertNotified(__('sale_return.finalize_failed'));
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Document operation rejected'
                && ($ctx['operation'] ?? null) === 'finalize'
                && ($ctx['origin'] ?? null) === EditSaleReturnInvoice::class
                && ($ctx['exception'] ?? null) === CashShiftException::class)
            ->once();

        // Unexpected Throwable inside Create & Finalize -> context attached + reported once + rollback (record null)
        $createMock = Mockery::mock(SaleInvoiceService::class)->makePartial();
        $createMock->shouldReceive('finalizeReturn')->andThrow(new \Exception('DB crash on create'));
        $this->instance(SaleInvoiceService::class, $createMock);

        Context::flush();
        Exceptions::fake();

        $createFinalizeAction = TestAction::make('createAndFinalize')
            ->schemaComponent('form-actions', schema: 'content');

        Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm([
                'invoice_number_input' => $invoice->invoice_number,
                'store_id' => $this->store->id,
                'customer_id' => $customer->id,
                'refund_method' => PaymentMethod::Cash->value,
                'return_reason' => 'Defect',
                'items' => [
                    [
                        'original_item_id' => $invoiceItem->id,
                        'product_variant_id' => $variant->id,
                        'max_returnable' => 5,
                        'quantity' => 1,
                        'unit_price' => 100,
                        'unit_discount_amount' => 0,
                        'unit_prorated_global_discount' => 0,
                        'effective_unit_refund' => 100,
                        'item_refund_total' => 100,
                    ],
                ],
            ])
            ->callAction($createFinalizeAction)
            ->assertNotified(__('sale_return.finalize_failed'));

        Exceptions::assertReported(\Exception::class);
        Log::shouldNotHaveReceived('error');
        $this->assertSame('finalize', Context::get('operation'));
        $this->assertSame($this->company->id, Context::get('company_id'));
        $this->assertSame($this->store->id, Context::get('store_id'));
        $this->assertSame($this->user->id, Context::get('user_id'));
        $this->assertSame(CreateSaleReturnInvoice::class, Context::get('origin'));
    }

    public function test_thermal_return_receipt_prints_refund_method_for_sale_return_only(): void
    {
        config()->set('app.bilingual_enabled', true);
        $this->actingAs($this->user);

        $customer = Customer::factory()->create(['company_id' => $this->company->id]);
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $customer->id,
            'status' => SaleInvoiceStatus::Finalized,
        ]);

        $saleReturn = SaleReturnInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $customer->id,
            'original_invoice_id' => $invoice->id,
            'refund_method' => PaymentMethod::Instapay,
            'total_refund_amount' => 120.00,
        ]);

        $this->withSession(['locale' => 'en'])
            ->get(route('invoice.print', ['type' => InvoiceType::SaleReturn->value, 'id' => $saleReturn->id, 'size' => 'thermal']))
            ->assertSuccessful()
            ->assertSee(__('sale_return.refund_method', [], 'en'))
            ->assertSee(PaymentMethod::Instapay->getLabel());

        app()->setLocale('ar');
        $this->withSession(['locale' => 'ar'])
            ->get(route('invoice.print', ['type' => InvoiceType::SaleReturn->value, 'id' => $saleReturn->id, 'size' => 'thermal']))
            ->assertSuccessful()
            ->assertSee(__('sale_return.refund_method', [], 'ar'))
            ->assertSee(PaymentMethod::Instapay->getLabel());

        // Legacy null refund_method SaleReturn prints cleanly without broken label
        $legacyReturn = SaleReturnInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $customer->id,
            'original_invoice_id' => $invoice->id,
            'refund_method' => null,
        ]);

        $this->withSession(['locale' => 'en'])
            ->get(route('invoice.print', ['type' => InvoiceType::SaleReturn->value, 'id' => $legacyReturn->id, 'size' => 'thermal']))
            ->assertSuccessful()
            ->assertDontSee(__('sale_return.refund_method', [], 'en'));

        // PurchaseReturn (shared template) prints cleanly without touching refund_method
        $vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Test Vendor',
            'is_active' => true,
        ]);
        $purchaseInvoice = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $vendor->id,
            'invoice_number' => 'PI-TEST-001',
            'subtotal' => 50,
            'total_before_tax' => 50,
            'total_tax_amount' => 0,
            'extra_items_total' => 0,
            'total_amount' => 50,
            'status' => PurchaseInvoiceStatus::Finalized,
            'received_at' => now()->toDateString(),
            'created_by' => $this->user->id,
        ]);
        $purchaseReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $vendor->id,
            'original_invoice_id' => $purchaseInvoice->id,
            'return_number' => 'PR-TEST-001',
            'return_reason' => 'Damaged',
            'status' => PurchaseReturnStatus::Finalized,
            'subtotal' => 50,
            'total_before_tax' => 50,
            'total_tax_amount' => 0,
            'extra_items_total' => 0,
            'total_amount' => 50,
            'returned_at' => now()->toDateString(),
            'created_by' => $this->user->id,
        ]);

        $this->get(route('invoice.print', ['type' => InvoiceType::PurchaseReturn->value, 'id' => $purchaseReturn->id, 'size' => 'thermal']))
            ->assertSuccessful()
            ->assertDontSee(__('sale_return.refund_method', [], 'en'));
    }

    public function test_table_shows_cash_source_filter_shift_link_and_two_way_view_link(): void
    {
        $this->company->update(['currency_symbol' => 'EGP']);
        $this->actingAs($this->user);

        $shift = CashShiftService::make()->openShift($this->store->id, $this->user->id, 500.00);
        $customer = Customer::factory()->create(['company_id' => $this->company->id]);
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $customer->id,
            'status' => SaleInvoiceStatus::Finalized,
        ]);

        $drawerReturn = SaleReturnInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $customer->id,
            'original_invoice_id' => $invoice->id,
            'cash_shift_id' => $shift->id,
            'refund_method' => PaymentMethod::Cash,
            'refund_cash_source' => CashSource::Drawer,
            'total_refund_amount' => 125.50,
        ]);
        $safeReturn = SaleReturnInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $customer->id,
            'original_invoice_id' => $invoice->id,
            'cash_shift_id' => $shift->id,
            'refund_method' => PaymentMethod::Cash,
            'refund_cash_source' => CashSource::StoreSafe,
            'total_refund_amount' => 200.00,
        ]);

        Livewire::test(ListSaleReturnInvoices::class)
            ->assertCanSeeTableRecords([$drawerReturn, $safeReturn])
            ->assertSee('EGP 125.50')
            ->filterTable('refund_cash_source', [CashSource::StoreSafe->value])
            ->assertCanSeeTableRecords([$safeReturn])
            ->assertCanNotSeeTableRecords([$drawerReturn]);

        // Authorized user sees two-way cash shift suffix link on ViewSaleReturnInvoice
        $expectedShiftUrl = CashShiftResource::getUrl('view', ['record' => $shift->id]);
        Livewire::test(ViewSaleReturnInvoice::class, ['record' => $drawerReturn->getKey()])
            ->assertSee($expectedShiftUrl, escape: false);

        // User without view_cash_shift does not see the link
        $noShiftViewUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $noShiftViewUser->givePermissionTo(['view_any_sale_return', 'view_sale_return']);
        $this->actingAs($noShiftViewUser);

        Livewire::test(ViewSaleReturnInvoice::class, ['record' => $drawerReturn->getKey()])
            ->assertDontSee($expectedShiftUrl, escape: false);
    }

    public function test_simplified_cash_source_rule_across_table_view_and_edit_pages(): void
    {
        $this->actingAs($this->user);

        $customer = Customer::factory()->create(['company_id' => $this->company->id]);
        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);
        $variant = ProductVariant::factory()->withStock(20)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
        ]);
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => $customer->id,
            'status' => SaleInvoiceStatus::Finalized,
            'return_status' => SaleInvoiceReturnStatus::None,
        ]);
        $invoiceItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $variant->id,
            'quantity' => 10,
            'unit_price' => 50,
            'line_total' => 500,
        ]);

        $makeCashDraft = function (?CashSource $source, ?PaymentMethod $method = PaymentMethod::Cash) use ($customer, $invoice, $invoiceItem, $variant): SaleReturnInvoice {
            $draft = SaleReturnInvoice::factory()->create([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'customer_id' => $customer->id,
                'original_invoice_id' => $invoice->id,
                'status' => SaleReturnStatus::Draft,
                'refund_method' => $method,
                'refund_cash_source' => $source,
                'total_refund_amount' => 50.00,
            ]);
            SaleReturnInvoiceItem::factory()->create([
                'sale_return_invoice_id' => $draft->id,
                'original_item_id' => $invoiceItem->id,
                'product_variant_id' => $variant->id,
                'quantity' => 1,
                'unit_price' => 50,
                'effective_unit_refund' => 50,
                'item_refund_total' => 50,
            ]);

            return $draft;
        };

        // 1. Open shift + null refund_cash_source -> plain modal rejects cleanly (no inline select)
        $shift = CashShiftService::make()->openShift($this->store->id, $this->user->id, 200.00);
        $nullSourceDraft = $makeCashDraft(null);

        Livewire::test(ListSaleReturnInvoices::class)
            ->callAction(TestAction::make('finalize')->table($nullSourceDraft))
            ->assertNotified(__('sale_return.finalize_failed'));
        $this->assertSame(SaleReturnStatus::Draft, $nullSourceDraft->fresh()->status);

        // 2. Open shift + null refund_method -> rejected unconditionally
        $nullMethodDraft = $makeCashDraft(null, null);
        Livewire::test(ViewSaleReturnInvoice::class, ['record' => $nullMethodDraft->getKey()])
            ->callAction('finalize')
            ->assertNotified(__('sale_return.finalize_failed'));
        $this->assertSame(SaleReturnStatus::Draft, $nullMethodDraft->fresh()->status);

        // 3. EditSaleReturnInvoice preserves StoreSafe across shift close -> reopen events (H3)
        $safeDraft = $makeCashDraft(CashSource::StoreSafe);
        $editComponent = Livewire::test(EditSaleReturnInvoice::class, ['record' => $safeDraft->getKey()])
            ->assertFormFieldDisabled('invoice_number_input')
            ->assertFormSet(['refund_cash_source' => CashSource::StoreSafe]);

        CashShiftService::make()->closeShift($shift, $this->user->id, 200.00);
        $editComponent->dispatch('cash-shift-updated');
        $shift2 = CashShiftService::make()->openShift($this->store->id, $this->user->id, 200.00);
        $editComponent->dispatch('cash-shift-updated')
            ->assertFormSet(['refund_cash_source' => CashSource::StoreSafe]);

        // 4. EditSaleReturnInvoice without open shift preserves StoreSafe on Draft save, clears on non-cash method
        CashShiftService::make()->closeShift($shift2, $this->user->id, 200.00);
        Livewire::test(EditSaleReturnInvoice::class, ['record' => $safeDraft->getKey()])
            ->fillForm(['notes' => 'Updated note without shift'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(CashSource::StoreSafe, $safeDraft->fresh()->refund_cash_source);

        Livewire::test(EditSaleReturnInvoice::class, ['record' => $safeDraft->getKey()])
            ->fillForm(['refund_method' => PaymentMethod::Card->value])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertNull($safeDraft->fresh()->refund_cash_source);

        // 5. Finalizing Drawer draft from Table without open shift succeeds, clears cash source, and shows sale_return toast (M5)
        $drawerDraft = $makeCashDraft(CashSource::Drawer);
        Livewire::test(ListSaleReturnInvoices::class)
            ->callAction(TestAction::make('finalize')->table($drawerDraft))
            ->assertHasNoActionErrors()
            ->assertNotified(__('sale_return.finalize_success'));

        $drawerDraft->refresh();
        $this->assertSame(SaleReturnStatus::Finalized, $drawerDraft->status);
        $this->assertNull($drawerDraft->cash_shift_id);
        $this->assertNull($drawerDraft->refund_cash_source);

        // 6. Finalizing StoreSafe draft from View without open shift clears cash source to null
        $safeDraftForView = $makeCashDraft(CashSource::StoreSafe);
        Livewire::test(ViewSaleReturnInvoice::class, ['record' => $safeDraftForView->getKey()])
            ->callAction('finalize')
            ->assertHasNoActionErrors()
            ->assertNotified(__('sale_return.finalize_success'));
        $safeDraftForView->refresh();
        $this->assertSame(SaleReturnStatus::Finalized, $safeDraftForView->status);
        $this->assertNull($safeDraftForView->cash_shift_id);
        $this->assertNull($safeDraftForView->refund_cash_source);

        // 7. Already-finalized Drawer return hides table finalize action and stays immutable on re-finalize (H2)
        $shift3 = CashShiftService::make()->openShift($this->store->id, $this->user->id, 200.00);
        $finalizedDrawer = $makeCashDraft(CashSource::Drawer);
        SaleInvoiceService::make()->finalizeReturn($finalizedDrawer, userId: $this->user->id);
        CashShiftService::make()->closeShift($shift3, $this->user->id, 150.00);

        Livewire::test(ListSaleReturnInvoices::class)
            ->assertActionHidden(TestAction::make('finalize')->table($finalizedDrawer));
        SaleInvoiceService::make()->finalizeReturn($finalizedDrawer, userId: $this->user->id);
        $this->assertSame(CashSource::Drawer, $finalizedDrawer->fresh()->refund_cash_source);
        $this->assertSame($shift3->id, $finalizedDrawer->fresh()->cash_shift_id);

        // 8. When back_office_require_open_shift = true, Table/View finalize rejects without shift
        $this->store->update(['back_office_require_open_shift' => true]);
        $blockedDraft = $makeCashDraft(CashSource::Drawer);
        Livewire::test(ViewSaleReturnInvoice::class, ['record' => $blockedDraft->getKey()])
            ->callAction('finalize')
            ->assertNotified(__('sale_return.finalize_failed'));
        $this->assertSame(SaleReturnStatus::Draft, $blockedDraft->fresh()->status);
    }

    public function test_can_create_and_finalize_sale_return_for_walk_in_customer_invoice(): void
    {
        $this->actingAs($this->user);

        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);
        $variant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
        ]);

        // Walk-in POS sale invoice has customer_id = null
        $walkInInvoice = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => null,
            'return_status' => SaleInvoiceReturnStatus::None,
        ]);

        $invoiceItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $walkInInvoice->id,
            'product_variant_id' => $variant->id,
            'quantity' => 2,
            'unit_price' => 100,
            'line_total' => 200,
        ]);

        $createFinalizeAction = TestAction::make('createAndFinalize')
            ->schemaComponent('form-actions', schema: 'content');

        Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm([
                'invoice_number_input' => $walkInInvoice->invoice_number,
                'store_id' => $this->store->id,
                'refund_method' => PaymentMethod::Cash->value,
                'return_reason' => 'Walk-in return',
                'items' => [
                    [
                        'original_item_id' => $invoiceItem->id,
                        'product_variant_id' => $variant->id,
                        'max_returnable' => 2,
                        'quantity' => 1,
                        'unit_price' => 100,
                        'unit_discount_amount' => 0,
                        'unit_prorated_global_discount' => 0,
                        'effective_unit_refund' => 100,
                        'item_refund_total' => 100,
                    ],
                ],
            ])
            ->callAction($createFinalizeAction)
            ->assertHasNoFormErrors();

        $returnInvoice = SaleReturnInvoice::query()
            ->where('original_invoice_id', $walkInInvoice->id)
            ->firstOrFail();

        $this->assertNull($returnInvoice->customer_id);
        $this->assertSame(SaleReturnStatus::Finalized, $returnInvoice->status);

        Livewire::test(ListSaleReturnInvoices::class)
            ->assertCanSeeTableRecords([$returnInvoice])
            ->assertSee(__('pos.walk_in'));
    }

    public function test_create_and_edit_finalize_validate_before_modal_and_reset_should_finalize(): void
    {
        $this->actingAs($this->user);

        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);
        $variant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
        ]);

        $invoice = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => null,
        ]);
        $invoiceItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $variant->id,
            'quantity' => 2,
            'unit_price' => 50,
            'line_total' => 100,
        ]);

        $createFinalizeAction = TestAction::make('createAndFinalize')
            ->schemaComponent('form-actions', schema: 'content');

        // Create page: missing return_reason fails during mountAction (modal stays closed, notification shown)
        Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm([
                'invoice_number_input' => $invoice->invoice_number,
                'store_id' => $this->store->id,
                'refund_method' => PaymentMethod::Cash->value,
                'return_reason' => null,
            ])
            ->mountAction($createFinalizeAction)
            ->assertHasFormErrors(['return_reason'])
            ->assertNotified(__('app.validation_error'))
            ->assertActionNotMounted($createFinalizeAction)
            ->assertSet('shouldFinalize', false);

        // Create page: action halts on missing items -> shouldFinalize resets so subsequent Save as Draft stays Draft
        $component = Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm([
                'invoice_number_input' => $invoice->invoice_number,
                'store_id' => $this->store->id,
                'refund_method' => PaymentMethod::Cash->value,
                'return_reason' => 'Defective',
                'items' => [],
            ])
            ->callAction($createFinalizeAction)
            ->assertNotified(__('sale_return.no_items_or_extras'))
            ->assertNotNotified(__('sale_return.finalize_success'))
            ->assertSet('shouldFinalize', false);

        $component
            ->fillForm([
                'items' => [
                    [
                        'original_item_id' => $invoiceItem->id,
                        'product_variant_id' => $variant->id,
                        'max_returnable' => 2,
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
            ->assertHasNoFormErrors();

        $saved = SaleReturnInvoice::query()->where('original_invoice_id', $invoice->id)->firstOrFail();
        $this->assertSame(SaleReturnStatus::Draft, $saved->status);

        // Edit page: missing return_reason fails during mountAction (modal stays closed, notification shown)
        Livewire::test(EditSaleReturnInvoice::class, ['record' => $saved->getKey()])
            ->fillForm(['return_reason' => ''])
            ->mountAction('finalize')
            ->assertHasFormErrors(['return_reason'])
            ->assertNotified(__('app.validation_error'))
            ->assertActionNotMounted('finalize')
            ->assertSet('shouldFinalize', false);
    }

    public function test_should_finalize_is_locked_and_user_without_finalize_permission_cannot_finalize(): void
    {
        $product = Product::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id]);
        $variant = ProductVariant::factory()->withStock(10)->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'product_id' => $product->id,
        ]);
        $invoice = SaleInvoice::factory()->finalized()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'customer_id' => null,
        ]);
        $invoiceItem = SaleInvoiceItem::factory()->create([
            'sale_invoice_id' => $invoice->id,
            'product_variant_id' => $variant->id,
            'quantity' => 2,
            'unit_price' => 50,
            'line_total' => 100,
        ]);

        $draftOnlyUser = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);
        $draftOnlyUser->givePermissionTo(['view_any_sale_return', 'view_sale_return', 'create_sale_return', 'update_sale_return']);
        $this->actingAs($draftOnlyUser);

        $createFinalizeAction = TestAction::make('createAndFinalize')
            ->schemaComponent('form-actions', schema: 'content');

        // Action is hidden/excluded for user without finalize_sale_return
        Livewire::test(CreateSaleReturnInvoice::class)
            ->assertActionDoesNotExist($createFinalizeAction)
            ->assertDontSee(__('sale_return.create_and_finalize'));

        // Tampering with locked shouldFinalize throws on both Create and Edit
        $saved = SaleReturnInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $invoice->id,
            'status' => SaleReturnStatus::Draft,
            'refund_method' => PaymentMethod::Cash,
        ]);

        foreach ([
            fn () => Livewire::test(CreateSaleReturnInvoice::class)->set('shouldFinalize', true),
            fn () => Livewire::test(EditSaleReturnInvoice::class, ['record' => $saved->getKey()])->set('shouldFinalize', true),
        ] as $tamper) {
            try {
                $tamper();
                $this->fail('Expected CannotUpdateLockedPropertyException for shouldFinalize.');
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }

        // Direct call to create saves Draft only (never finalizes)
        Livewire::test(CreateSaleReturnInvoice::class)
            ->fillForm([
                'invoice_number_input' => $invoice->invoice_number,
                'store_id' => $this->store->id,
                'refund_method' => PaymentMethod::Cash->value,
                'return_reason' => 'Draft only',
                'items' => [
                    [
                        'original_item_id' => $invoiceItem->id,
                        'product_variant_id' => $variant->id,
                        'max_returnable' => 2,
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
            ->assertHasNoFormErrors();

        $created = SaleReturnInvoice::query()->where('id', '!=', $saved->id)->firstOrFail();
        $this->assertSame(SaleReturnStatus::Draft, $created->status);
    }

    public function test_query_string_original_invoice_id_ignores_unfinalized_draft_invoice(): void
    {
        $this->actingAs($this->user);

        $draftInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'status' => SaleInvoiceStatus::Draft,
        ]);

        request()->merge(['original_invoice_id' => $draftInvoice->id]);

        Livewire::test(CreateSaleReturnInvoice::class)
            ->assertFormSet([
                'invoice_number_input' => null,
                'customer_id' => null,
            ]);
    }

    public function test_finalize_modal_description_appends_no_shift_warning_only_when_applicable(): void
    {
        $this->actingAs($this->user);
        $base = 'Confirm finalization?';

        // 1. Cash + saved source + no open shift + back_office_require_open_shift=false => warning callout appended
        $this->store->update(['back_office_require_open_shift' => false]);
        $result = SaleReturnInvoiceForm::finalizeModalDescription($base, $this->store->id, PaymentMethod::Cash, CashSource::Drawer);
        $this->assertInstanceOf(HtmlString::class, $result);
        $this->assertStringContainsString($base, $result->toHtml());
        $this->assertStringContainsString(e(__('sale_return.finalize_no_shift_clears_cash_source')), $result->toHtml());

        // 2. Non-cash or null cash source => base description only
        $this->assertSame(
            $base,
            SaleReturnInvoiceForm::finalizeModalDescription($base, $this->store->id, PaymentMethod::Card, CashSource::Drawer)
        );
        $this->assertSame(
            $base,
            SaleReturnInvoiceForm::finalizeModalDescription($base, $this->store->id, PaymentMethod::Cash, null)
        );

        // 3. back_office_require_open_shift=true => base description only (finalization is blocked, not cleared)
        $this->store->update(['back_office_require_open_shift' => true]);
        $this->assertSame(
            $base,
            SaleReturnInvoiceForm::finalizeModalDescription($base, $this->store->id, PaymentMethod::Cash, CashSource::Drawer)
        );

        // 4. Open shift exists => base description only
        $this->store->update(['back_office_require_open_shift' => false]);
        CashShiftService::make()->openShift($this->store->id, $this->user->id, 100.00);
        $this->assertSame(
            $base,
            SaleReturnInvoiceForm::finalizeModalDescription($base, $this->store->id, PaymentMethod::Cash, CashSource::Drawer)
        );
    }
}
