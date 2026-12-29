<?php

namespace Tests\Feature\Filament;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseReturnStatus;
use App\Enums\Roles;
use App\Enums\SaleInvoiceReturnStatus;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SaleReturnStatus;
use App\Exceptions\PurchaseInvoiceException;
use App\Exceptions\SaleInvoiceException;
use App\Exceptions\SaleReturnException;
use App\Filament\Resources\PurchaseInvoices\Pages\CreatePurchaseInvoice;
use App\Filament\Resources\PurchaseInvoices\Pages\EditPurchaseInvoice;
use App\Filament\Resources\PurchaseReturns\Pages\CreatePurchaseReturn;
use App\Filament\Resources\PurchaseReturns\Pages\EditPurchaseReturn;
use App\Filament\Resources\SaleInvoices\Pages\CreateSaleInvoice;
use App\Filament\Resources\SaleInvoices\Pages\EditSaleInvoice;
use App\Filament\Resources\SaleReturnInvoices\Pages\CreateSaleReturnInvoice;
use App\Filament\Resources\SaleReturnInvoices\Pages\EditSaleReturnInvoice;
use App\Models\Company;
use App\Models\Customer;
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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SavesAndFinalizesDocumentTest extends TestCase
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

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function pageProvider(): array
    {
        return [
            'sale_invoice_create' => ['sale_invoice', 'create'],
            'sale_invoice_edit' => ['sale_invoice', 'edit'],
            'sale_return_create' => ['sale_return', 'create'],
            'sale_return_edit' => ['sale_return', 'edit'],
            'purchase_invoice_create' => ['purchase_invoice', 'create'],
            'purchase_invoice_edit' => ['purchase_invoice', 'edit'],
            'purchase_return_create' => ['purchase_return', 'create'],
            'purchase_return_edit' => ['purchase_return', 'edit'],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function pageLocaleProvider(): array
    {
        $rows = [];
        foreach (self::pageProvider() as $key => [$type, $mode]) {
            $rows["{$key}_en"] = [$type, $mode, 'en'];
            $rows["{$key}_ar"] = [$type, $mode, 'ar'];
        }

        return $rows;
    }

    /**
     * @return array{
     *     page: class-string,
     *     model: class-string<Model>,
     *     record: ?Model,
     *     form_data: array<string, mixed>,
     *     lang_file: string,
     *     draft_status: mixed,
     *     finalized_status: mixed,
     *     service_class: class-string,
     *     recalc_method: string,
     *     finalize_method: string,
     *     rejection_exception: \Throwable,
     *     finalize_action: TestAction|string,
     *     edit_note_field: string,
     *     original_note: ?string,
     *     updated_note: string,
     *     create_permission: string,
     *     update_permission: string,
     *     finalize_permission: string,
     *     initial_count: int
     * }
     */
    private function makePageFixture(string $type, string $mode): array
    {
        if ($type === 'sale_invoice') {
            $draft = null;
            if ($mode === 'edit') {
                $draft = SaleInvoice::factory()->create([
                    'company_id' => $this->company->id,
                    'store_id' => $this->store->id,
                    'customer_id' => $this->customer->id,
                    'payment_method' => PaymentMethod::Card,
                    'status' => SaleInvoiceStatus::Draft,
                    'notes' => 'Original SI note',
                    'subtotal' => 50,
                    'total_before_tax' => 50,
                    'total_amount' => 50,
                ]);
                SaleInvoiceItem::factory()->create([
                    'sale_invoice_id' => $draft->id,
                    'product_variant_id' => $this->variant->id,
                    'quantity' => 1,
                    'unit_price' => 50,
                    'line_total' => 50,
                ]);
            }

            return [
                'page' => $mode === 'create' ? CreateSaleInvoice::class : EditSaleInvoice::class,
                'model' => SaleInvoice::class,
                'record' => $draft,
                'form_data' => [
                    'store_id' => $this->store->id,
                    'customer_id' => $this->customer->id,
                    'payment_method' => PaymentMethod::Card->value,
                    'notes' => 'Updated SI note',
                    'items' => [
                        'item1' => [
                            'product_variant_id' => $this->variant->id,
                            'price_type' => PriceType::Retail->value,
                            'quantity' => 2,
                            'unit_price' => 50.00,
                        ],
                    ],
                ],
                'lang_file' => 'sale_invoice',
                'draft_status' => SaleInvoiceStatus::Draft,
                'finalized_status' => SaleInvoiceStatus::Finalized,
                'service_class' => SaleInvoiceService::class,
                'recalc_method' => 'recalculateTotals',
                'finalize_method' => 'finalize',
                'rejection_exception' => SaleInvoiceException::noItemsOrExtras(),
                'finalize_action' => TestAction::make($mode === 'create' ? 'createAndFinalize' : 'finalize')
                    ->schemaComponent('form-actions', schema: 'content'),
                'edit_note_field' => 'notes',
                'original_note' => 'Original SI note',
                'updated_note' => 'Updated SI note',
                'create_permission' => 'create_sale_invoice',
                'update_permission' => 'update_sale_invoice',
                'finalize_permission' => 'finalize_sale_invoice',
                'initial_count' => SaleInvoice::query()->count(),
            ];
        }

        if ($type === 'sale_return') {
            $original = SaleInvoice::factory()->finalized()->create([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'customer_id' => $this->customer->id,
                'payment_method' => PaymentMethod::Card,
                'return_status' => SaleInvoiceReturnStatus::None,
                'total_amount' => 150,
            ]);
            $originalItem = SaleInvoiceItem::factory()->create([
                'sale_invoice_id' => $original->id,
                'product_variant_id' => $this->variant->id,
                'quantity' => 3,
                'unit_price' => 50,
                'line_total' => 150,
            ]);
            $draft = null;
            if ($mode === 'edit') {
                $draft = SaleReturnInvoice::factory()->create([
                    'company_id' => $this->company->id,
                    'store_id' => $this->store->id,
                    'customer_id' => $this->customer->id,
                    'original_invoice_id' => $original->id,
                    'status' => SaleReturnStatus::Draft,
                    'refund_method' => PaymentMethod::Card,
                    'return_reason' => 'Original SR reason',
                    'total_refund_amount' => 50,
                ]);
                SaleReturnInvoiceItem::factory()->create([
                    'sale_return_invoice_id' => $draft->id,
                    'original_item_id' => $originalItem->id,
                    'product_variant_id' => $this->variant->id,
                    'quantity' => 1,
                    'unit_price' => 50,
                    'effective_unit_refund' => 50,
                    'item_refund_total' => 50,
                ]);
            }

            return [
                'page' => $mode === 'create' ? CreateSaleReturnInvoice::class : EditSaleReturnInvoice::class,
                'model' => SaleReturnInvoice::class,
                'record' => $draft,
                'form_data' => $mode === 'create'
                    ? [
                        'invoice_number_input' => $original->invoice_number,
                        'original_invoice_id' => $original->id,
                        'store_id' => $this->store->id,
                        'customer_id' => $this->customer->id,
                        'refund_method' => PaymentMethod::Card->value,
                        'return_reason' => 'Updated SR reason',
                        'items' => [
                            [
                                'original_item_id' => $originalItem->id,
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
                    ]
                    : [
                        'refund_method' => PaymentMethod::Card->value,
                        'return_reason' => 'Updated SR reason',
                    ],
                'lang_file' => 'sale_return',
                'draft_status' => SaleReturnStatus::Draft,
                'finalized_status' => SaleReturnStatus::Finalized,
                'service_class' => SaleInvoiceService::class,
                'recalc_method' => 'recalculateReturnTotals',
                'finalize_method' => 'finalizeReturn',
                'rejection_exception' => SaleReturnException::exceedsReturnableQuantity(3.0, 'Product'),
                'finalize_action' => $mode === 'create'
                    ? TestAction::make('createAndFinalize')->schemaComponent('form-actions', schema: 'content')
                    : 'finalize',
                'edit_note_field' => 'return_reason',
                'original_note' => 'Original SR reason',
                'updated_note' => 'Updated SR reason',
                'create_permission' => 'create_sale_return',
                'update_permission' => 'update_sale_return',
                'finalize_permission' => 'finalize_sale_return',
                'initial_count' => SaleReturnInvoice::query()->count(),
            ];
        }

        if ($type === 'purchase_invoice') {
            $draft = null;
            if ($mode === 'edit') {
                $draft = PurchaseInvoice::create([
                    'company_id' => $this->company->id,
                    'store_id' => $this->store->id,
                    'vendor_id' => $this->vendor->id,
                    'invoice_number' => 'PI-EDIT-'.uniqid(),
                    'status' => PurchaseInvoiceStatus::Draft,
                    'received_at' => now()->toDateString(),
                    'created_by' => $this->admin->id,
                    'notes' => 'Original PI note',
                    'subtotal' => 30,
                    'total_before_tax' => 30,
                    'total_amount' => 30,
                ]);
                PurchaseInvoiceItem::create([
                    'purchase_invoice_id' => $draft->id,
                    'product_variant_id' => $this->variant->id,
                    'quantity' => 1,
                    'unit_cost' => 30,
                    'subtotal' => 30,
                    'tax_rate' => 0,
                    'tax_amount' => 0,
                    'line_total' => 30,
                ]);
            }

            return [
                'page' => $mode === 'create' ? CreatePurchaseInvoice::class : EditPurchaseInvoice::class,
                'model' => PurchaseInvoice::class,
                'record' => $draft,
                'form_data' => [
                    'store_id' => $this->store->id,
                    'vendor_id' => $this->vendor->id,
                    'received_at' => now()->toDateString(),
                    'notes' => 'Updated PI note',
                    'items' => [
                        'item1' => [
                            'product_variant_id' => $this->variant->id,
                            'quantity' => 2,
                            'unit_cost' => 30.00,
                        ],
                    ],
                ],
                'lang_file' => 'purchase_invoice',
                'draft_status' => PurchaseInvoiceStatus::Draft,
                'finalized_status' => PurchaseInvoiceStatus::Finalized,
                'service_class' => PurchaseInvoiceService::class,
                'recalc_method' => 'recalculateTotals',
                'finalize_method' => 'finalize',
                'rejection_exception' => PurchaseInvoiceException::invoiceNoItemsOrExtras(),
                'finalize_action' => TestAction::make($mode === 'create' ? 'createAndFinalize' : 'finalize')
                    ->schemaComponent('form-actions', schema: 'content'),
                'edit_note_field' => 'notes',
                'original_note' => 'Original PI note',
                'updated_note' => 'Updated PI note',
                'create_permission' => 'create_purchase_invoice',
                'update_permission' => 'update_purchase_invoice',
                'finalize_permission' => 'finalize_purchase_invoice',
                'initial_count' => PurchaseInvoice::query()->count(),
            ];
        }

        $originalPurchase = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'invoice_number' => 'PI-ORIG-'.uniqid(),
            'status' => PurchaseInvoiceStatus::Finalized,
            'received_at' => now()->toDateString(),
            'created_by' => $this->admin->id,
        ]);
        $originalPurchaseItem = PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $originalPurchase->id,
            'product_variant_id' => $this->variant->id,
            'quantity' => 4,
            'unit_cost' => 30,
            'subtotal' => 120,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'line_total' => 120,
        ]);
        $draft = null;
        if ($mode === 'edit') {
            $draft = PurchaseReturn::create([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'vendor_id' => $this->vendor->id,
                'original_invoice_id' => $originalPurchase->id,
                'return_number' => 'PR-EDIT-'.uniqid(),
                'return_reason' => 'Original PR reason',
                'status' => PurchaseReturnStatus::Draft,
                'returned_at' => now()->toDateString(),
                'created_by' => $this->admin->id,
            ]);
            PurchaseReturnItem::create([
                'purchase_return_id' => $draft->id,
                'original_item_id' => $originalPurchaseItem->id,
                'product_variant_id' => $this->variant->id,
                'quantity' => 1,
                'unit_cost' => 30,
                'unit_discount_amount' => 0,
                'unit_prorated_global_discount' => 0,
                'effective_unit_refund' => 30,
                'subtotal' => 30,
                'tax_rate' => 0,
                'tax_amount' => 0,
                'line_total' => 30,
            ]);
        }

        return [
            'page' => $mode === 'create' ? CreatePurchaseReturn::class : EditPurchaseReturn::class,
            'model' => PurchaseReturn::class,
            'record' => $draft,
            'form_data' => $mode === 'create'
                ? [
                    'invoice_number_input' => $originalPurchase->invoice_number,
                    'return_reason' => 'Updated PR reason',
                    'items' => [
                        'item1' => [
                            'original_item_id' => $originalPurchaseItem->id,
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
                ]
                : [
                    'return_reason' => 'Updated PR reason',
                ],
            'lang_file' => 'purchase_return',
            'draft_status' => PurchaseReturnStatus::Draft,
            'finalized_status' => PurchaseReturnStatus::Finalized,
            'service_class' => PurchaseInvoiceService::class,
            'recalc_method' => 'recalculateReturnTotals',
            'finalize_method' => 'finalizeReturn',
            'rejection_exception' => PurchaseInvoiceException::returnNoItemsOrExtras(),
            'finalize_action' => TestAction::make($mode === 'create' ? 'createAndFinalize' : 'finalize')
                ->schemaComponent('form-actions', schema: 'content'),
            'edit_note_field' => 'return_reason',
            'original_note' => 'Original PR reason',
            'updated_note' => 'Updated PR reason',
            'create_permission' => 'create_purchase_return',
            'update_permission' => 'update_purchase_return',
            'finalize_permission' => 'finalize_purchase_return',
            'initial_count' => PurchaseReturn::query()->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function mountPage(array $fixture, string $mode): Testable
    {
        return $mode === 'create'
            ? Livewire::test($fixture['page'])
            : Livewire::test($fixture['page'], ['record' => $fixture['record']->getKey()]);
    }

    #[DataProvider('pageProvider')]
    public function test_save_as_draft_recalculates_without_finalizing(string $type, string $mode): void
    {
        $fixture = $this->makePageFixture($type, $mode);

        $component = $this->mountPage($fixture, $mode)
            ->fillForm($fixture['form_data']);

        if ($mode === 'create') {
            $component->call('create')->assertHasNoFormErrors();
            $this->assertSame($fixture['initial_count'] + 1, $fixture['model']::query()->count());
            $saved = $fixture['model']::query()->latest('id')->firstOrFail();
        } else {
            $component->call('save')->assertHasNoFormErrors();
            $saved = $fixture['record']->fresh();
        }

        $this->assertSame($fixture['draft_status'], $saved->status);
        $this->assertNull($saved->finalized_at);
        $component->assertSet('shouldFinalize', false);
    }

    #[DataProvider('pageLocaleProvider')]
    public function test_recalculate_rejection_rolls_back_logs_warning_and_clears_create_record(string $type, string $mode, string $locale): void
    {
        App::setLocale($locale);
        $fixture = $this->makePageFixture($type, $mode);

        $mock = Mockery::mock($fixture['service_class'])->makePartial();
        $mock->shouldReceive($fixture['recalc_method'])->andThrow($fixture['rejection_exception']);
        $this->instance($fixture['service_class'], $mock);

        Log::spy();
        Exceptions::fake();

        $component = $this->mountPage($fixture, $mode)
            ->fillForm($fixture['form_data'])
            ->call($mode === 'create' ? 'create' : 'save')
            ->assertNotified(__("{$fixture['lang_file']}.recalculate_failed"))
            ->assertSet('shouldFinalize', false);

        if ($mode === 'create') {
            $this->assertSame($fixture['initial_count'], $fixture['model']::query()->count());
            $this->assertNull($component->instance()->record);
            $component->call('$refresh')->assertOk();
        } else {
            $this->assertSame($fixture['original_note'], $fixture['record']->fresh()->getAttribute($fixture['edit_note_field']));
            $this->assertNotNull($component->instance()->record);
            $this->assertSame($fixture['record']->getKey(), $component->instance()->record->getKey());
        }

        Exceptions::assertNothingReported();
        Log::shouldNotHaveReceived('error');
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Document operation rejected'
                && ($ctx['operation'] ?? null) === 'recalculate'
                && ($ctx['origin'] ?? null) === $fixture['page']
                && ($ctx['exception'] ?? null) === $fixture['rejection_exception']::class)
            ->once();
    }

    #[DataProvider('pageProvider')]
    public function test_create_or_save_and_finalize_happy_path_notifies_and_finalizes(string $type, string $mode): void
    {
        $fixture = $this->makePageFixture($type, $mode);

        $this->mountPage($fixture, $mode)
            ->fillForm($fixture['form_data'])
            ->callAction($fixture['finalize_action'])
            ->assertHasNoFormErrors()
            ->assertNotified(__("{$fixture['lang_file']}.finalize_success"))
            ->assertSet('shouldFinalize', false);

        $saved = $mode === 'create'
            ? $fixture['model']::query()->latest('id')->firstOrFail()
            : $fixture['record']->fresh();

        $this->assertSame($fixture['finalized_status'], $saved->status);
        $this->assertNotNull($saved->finalized_at);
    }

    #[DataProvider('pageProvider')]
    public function test_finalize_rejection_is_atomic_and_resets_should_finalize(string $type, string $mode): void
    {
        $fixture = $this->makePageFixture($type, $mode);

        $mock = Mockery::mock($fixture['service_class'])->makePartial();
        $mock->shouldReceive($fixture['finalize_method'])->andThrow($fixture['rejection_exception']);
        $this->instance($fixture['service_class'], $mock);

        Log::spy();
        Exceptions::fake();

        $component = $this->mountPage($fixture, $mode)
            ->fillForm($fixture['form_data'])
            ->callAction($fixture['finalize_action'])
            ->assertNotified(__("{$fixture['lang_file']}.finalize_failed"))
            ->assertSet('shouldFinalize', false);

        if ($mode === 'create') {
            $this->assertSame($fixture['initial_count'], $fixture['model']::query()->count());
            $this->assertNull($component->instance()->record);
        } else {
            $fresh = $fixture['record']->fresh();
            $this->assertSame($fixture['draft_status'], $fresh->status);
            $this->assertSame($fixture['original_note'], $fresh->getAttribute($fixture['edit_note_field']));
        }

        Exceptions::assertNothingReported();
        Log::shouldNotHaveReceived('error');
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Document operation rejected'
                && ($ctx['operation'] ?? null) === 'finalize'
                && ($ctx['origin'] ?? null) === $fixture['page'])
            ->once();
    }

    #[DataProvider('pageProvider')]
    public function test_unexpected_error_in_finalize_reports_once_masks_and_rolls_back(string $type, string $mode): void
    {
        $fixture = $this->makePageFixture($type, $mode);
        $secretError = 'SQLSTATE[40001]: secret crash';

        $mock = Mockery::mock($fixture['service_class'])->makePartial();
        $mock->shouldReceive($fixture['finalize_method'])->andThrow(new RuntimeException($secretError));
        $this->instance($fixture['service_class'], $mock);

        Context::flush();
        Log::spy();
        Exceptions::fake();
        session()->forget('filament.notifications');

        $component = $this->mountPage($fixture, $mode)
            ->fillForm($fixture['form_data'])
            ->callAction($fixture['finalize_action'])
            ->assertSet('shouldFinalize', false);

        if ($mode === 'create') {
            $this->assertSame($fixture['initial_count'], $fixture['model']::query()->count());
            $this->assertNull($component->instance()->record);
        } else {
            $this->assertSame($fixture['draft_status'], $fixture['record']->fresh()->status);
        }

        Exceptions::assertReported(RuntimeException::class);
        Log::shouldNotHaveReceived('error');
        $this->assertSame('finalize', Context::get('operation'));
        $this->assertSame($fixture['page'], Context::get('origin'));

        $notifications = array_values(session()->get('filament.notifications', []));
        $last = end($notifications);
        $this->assertSame(__("{$fixture['lang_file']}.finalize_failed"), $last['title'] ?? null);
        $this->assertSame(__('app.unexpected_error'), $last['body'] ?? null);
        $this->assertStringNotContainsString($secretError, (string) ($last['body'] ?? ''));
    }

    public function test_missing_finalize_permission_throws_authorization_exception_and_rolls_back(): void
    {
        $fixture = $this->makePageFixture('sale_invoice', 'create');
        $creatorRole = Role::create([
            'name' => 'creator-only-'.uniqid(),
            'company_id' => $this->company->id,
            'guard_name' => 'web',
        ]);
        $creatorRole->givePermissionTo(['view_any_sale_invoice', 'create_sale_invoice']);

        $creatorOnly = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $creatorOnly->assignRole($creatorRole);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($creatorOnly);

        $authProbe = new class extends CreateSaleInvoice
        {
            public function triggerUnauthorizedFinalize(): void
            {
                $this->runWithFinalize(fn () => $this->create());
            }
        };

        try {
            Livewire::test($authProbe::class)
                ->fillForm($fixture['form_data'])
                ->call('triggerUnauthorizedFinalize')
                ->assertForbidden();
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $this->assertSame(0, SaleInvoice::query()->count());
    }

    public function test_should_finalize_resets_after_validation_failure(): void
    {
        $probe = new class extends CreateSaleInvoice
        {
            public function attemptInvalidFinalize(): void
            {
                $this->runWithFinalize(fn () => $this->create());
            }
        };

        $component = Livewire::test($probe::class)
            ->fillForm(['items' => []])
            ->call('attemptInvalidFinalize')
            ->assertSet('shouldFinalize', false);

        $this->assertFalse($component->instance()->shouldFinalize);
    }

    public function test_translation_contract_resolves_required_keys_in_en_and_ar(): void
    {
        $files = ['sale_invoice', 'sale_return', 'purchase_invoice', 'purchase_return'];
        $requiredKeys = ['recalculate_failed', 'finalize_failed', 'finalize_success'];

        foreach (['en', 'ar'] as $locale) {
            App::setLocale($locale);

            foreach (['app.unexpected_error', 'app.operation_failed'] as $appKey) {
                $value = __($appKey);
                $this->assertNotSame($appKey, $value, "Missing translation {$appKey} for locale {$locale}");
                $this->assertNotSame('', trim($value));
            }

            foreach ($files as $file) {
                foreach ($requiredKeys as $key) {
                    $fullKey = "{$file}.{$key}";
                    $value = __($fullKey);
                    $this->assertNotSame($fullKey, $value, "Missing translation {$fullKey} for locale {$locale}");
                    $this->assertNotSame('', trim($value));
                }
            }
        }
    }
}
