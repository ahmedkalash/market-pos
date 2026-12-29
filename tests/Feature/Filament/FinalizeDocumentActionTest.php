<?php

namespace Tests\Feature\Filament;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\PaymentMethod;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseReturnStatus;
use App\Enums\Roles;
use App\Enums\SaleInvoiceReturnStatus;
use App\Enums\SaleInvoiceStatus;
use App\Enums\SaleReturnStatus;
use App\Exceptions\BusinessLogicException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\PurchaseInvoiceException;
use App\Exceptions\SaleInvoiceException;
use App\Exceptions\SaleReturnException;
use App\Filament\Actions\FinalizeDocumentAction;
use App\Filament\Resources\PurchaseInvoices\Pages\ListPurchaseInvoices;
use App\Filament\Resources\PurchaseInvoices\Pages\ViewPurchaseInvoice;
use App\Filament\Resources\PurchaseReturns\Pages\ListPurchaseReturns;
use App\Filament\Resources\PurchaseReturns\Pages\ViewPurchaseReturn;
use App\Filament\Resources\SaleInvoices\Pages\ListSaleInvoices;
use App\Filament\Resources\SaleInvoices\Pages\ViewSaleInvoice;
use App\Filament\Resources\SaleReturnInvoices\Pages\ListSaleReturnInvoices;
use App\Filament\Resources\SaleReturnInvoices\Pages\ViewSaleReturnInvoice;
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
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\Testing\TestAction;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Exceptions\Cancel;
use Filament\Support\Exceptions\Halt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Livewire\Component;
use Livewire\Livewire;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class FinalizeDocumentActionTest extends TestCase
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
    public static function documentSurfacesProvider(): array
    {
        return [
            'sale_invoice_table' => ['sale_invoice', 'table'],
            'sale_invoice_view' => ['sale_invoice', 'view'],
            'sale_return_table' => ['sale_return', 'table'],
            'sale_return_view' => ['sale_return', 'view'],
            'purchase_invoice_table' => ['purchase_invoice', 'table'],
            'purchase_invoice_view' => ['purchase_invoice', 'view'],
            'purchase_return_table' => ['purchase_return', 'table'],
            'purchase_return_view' => ['purchase_return', 'view'],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function documentSurfacesWithLocalesProvider(): array
    {
        $rows = [];
        foreach (self::documentSurfacesProvider() as $key => [$type, $surface]) {
            $rows["{$key}_en"] = [$type, $surface, 'en'];
            $rows["{$key}_ar"] = [$type, $surface, 'ar'];
        }

        return $rows;
    }

    /**
     * @return array{record: Model, list_page: class-string, view_page: class-string, lang_file: string, permission: string, finalized_status: mixed, draft_status: mixed, stock_delta: float, service_class: class-string, service_method: string}
     */
    private function makeDocumentFixture(string $type, bool $withItems = true, float $itemQty = 2.0): array
    {
        if ($type === 'sale_invoice') {
            $record = SaleInvoice::factory()->create([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'customer_id' => $this->customer->id,
                'payment_method' => PaymentMethod::Card,
                'status' => SaleInvoiceStatus::Draft,
                'subtotal' => $withItems ? $itemQty * 50 : 0,
                'total_before_tax' => $withItems ? $itemQty * 50 : 0,
                'total_amount' => $withItems ? $itemQty * 50 : 0,
            ]);
            if ($withItems) {
                SaleInvoiceItem::factory()->create([
                    'sale_invoice_id' => $record->id,
                    'product_variant_id' => $this->variant->id,
                    'quantity' => $itemQty,
                    'unit_price' => 50,
                    'line_total' => $itemQty * 50,
                ]);
            }

            return [
                'record' => $record,
                'list_page' => ListSaleInvoices::class,
                'view_page' => ViewSaleInvoice::class,
                'lang_file' => 'sale_invoice',
                'permission' => 'finalize_sale_invoice',
                'finalized_status' => SaleInvoiceStatus::Finalized,
                'draft_status' => SaleInvoiceStatus::Draft,
                'stock_delta' => -$itemQty,
                'service_class' => SaleInvoiceService::class,
                'service_method' => 'finalize',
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
            $record = SaleReturnInvoice::factory()->create([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'customer_id' => $this->customer->id,
                'original_invoice_id' => $original->id,
                'status' => SaleReturnStatus::Draft,
                'refund_method' => PaymentMethod::Card,
                'total_refund_amount' => $withItems ? $itemQty * 50 : 0,
            ]);
            if ($withItems) {
                SaleReturnInvoiceItem::factory()->create([
                    'sale_return_invoice_id' => $record->id,
                    'original_item_id' => $originalItem->id,
                    'product_variant_id' => $this->variant->id,
                    'quantity' => $itemQty,
                    'unit_price' => 50,
                    'effective_unit_refund' => 50,
                    'item_refund_total' => $itemQty * 50,
                ]);
            }

            return [
                'record' => $record,
                'list_page' => ListSaleReturnInvoices::class,
                'view_page' => ViewSaleReturnInvoice::class,
                'lang_file' => 'sale_return',
                'permission' => 'finalize_sale_return',
                'finalized_status' => SaleReturnStatus::Finalized,
                'draft_status' => SaleReturnStatus::Draft,
                'stock_delta' => $itemQty,
                'service_class' => SaleInvoiceService::class,
                'service_method' => 'finalizeReturn',
            ];
        }

        if ($type === 'purchase_invoice') {
            $record = PurchaseInvoice::create([
                'company_id' => $this->company->id,
                'store_id' => $this->store->id,
                'vendor_id' => $this->vendor->id,
                'invoice_number' => 'PI-'.uniqid(),
                'status' => PurchaseInvoiceStatus::Draft,
                'received_at' => now()->toDateString(),
                'created_by' => $this->admin->id,
                'subtotal' => $withItems ? $itemQty * 30 : 0,
                'total_before_tax' => $withItems ? $itemQty * 30 : 0,
                'total_amount' => $withItems ? $itemQty * 30 : 0,
            ]);
            if ($withItems) {
                PurchaseInvoiceItem::create([
                    'purchase_invoice_id' => $record->id,
                    'product_variant_id' => $this->variant->id,
                    'quantity' => $itemQty,
                    'unit_cost' => 30,
                    'subtotal' => $itemQty * 30,
                    'tax_rate' => 0,
                    'tax_amount' => 0,
                    'line_total' => $itemQty * 30,
                ]);
            }

            return [
                'record' => $record,
                'list_page' => ListPurchaseInvoices::class,
                'view_page' => ViewPurchaseInvoice::class,
                'lang_file' => 'purchase_invoice',
                'permission' => 'finalize_purchase_invoice',
                'finalized_status' => PurchaseInvoiceStatus::Finalized,
                'draft_status' => PurchaseInvoiceStatus::Draft,
                'stock_delta' => $itemQty,
                'service_class' => PurchaseInvoiceService::class,
                'service_method' => 'finalize',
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
        $record = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $this->vendor->id,
            'original_invoice_id' => $originalPurchase->id,
            'return_number' => 'PR-'.uniqid(),
            'return_reason' => 'Defect',
            'status' => PurchaseReturnStatus::Draft,
            'returned_at' => now()->toDateString(),
            'created_by' => $this->admin->id,
        ]);
        if ($withItems) {
            PurchaseReturnItem::create([
                'purchase_return_id' => $record->id,
                'original_item_id' => $originalPurchaseItem->id,
                'product_variant_id' => $this->variant->id,
                'quantity' => $itemQty,
                'unit_cost' => 30,
                'subtotal' => $itemQty * 30,
                'tax_rate' => 0,
                'tax_amount' => 0,
                'line_total' => $itemQty * 30,
            ]);
        }

        return [
            'record' => $record,
            'list_page' => ListPurchaseReturns::class,
            'view_page' => ViewPurchaseReturn::class,
            'lang_file' => 'purchase_return',
            'permission' => 'finalize_purchase_return',
            'finalized_status' => PurchaseReturnStatus::Finalized,
            'draft_status' => PurchaseReturnStatus::Draft,
            'stock_delta' => -$itemQty,
            'service_class' => PurchaseInvoiceService::class,
            'service_method' => 'finalizeReturn',
        ];
    }

    /**
     * @param  array{record: Model, list_page: class-string, view_page: class-string, lang_file: string, permission: string, finalized_status: mixed, draft_status: mixed, stock_delta: float, service_class: class-string, service_method: string}  $fixture
     */
    private function callFinalizeAction(array $fixture, string $surface): mixed
    {
        if ($surface === 'table') {
            return Livewire::test($fixture['list_page'])
                ->callAction(TestAction::make('finalize')->table($fixture['record']));
        }

        return Livewire::test($fixture['view_page'], ['record' => $fixture['record']->getKey()])
            ->callAction('finalize');
    }

    #[DataProvider('documentSurfacesWithLocalesProvider')]
    public function test_happy_path_finalizes_document_updates_stock_and_notifies(string $type, string $surface, string $locale): void
    {
        App::setLocale($locale);
        $fixture = $this->makeDocumentFixture($type, withItems: true, itemQty: 2.0);
        $startingStock = (float) $this->variant->fresh()->quantity;

        $component = $this->callFinalizeAction($fixture, $surface)
            ->assertNotified(__("{$fixture['lang_file']}.finalize_success"));

        $fresh = $fixture['record']->fresh();
        $this->assertSame($fixture['finalized_status'], $fresh->status);
        $this->assertNotNull($fresh->finalized_at);
        $this->assertSame($startingStock + $fixture['stock_delta'], (float) $this->variant->fresh()->quantity);
        $this->assertSame(1, InventoryMovement::query()->count());

        if ($surface === 'view') {
            $component->assertSet('data.status', $fixture['finalized_status']->value);
        }
    }

    #[DataProvider('documentSurfacesWithLocalesProvider')]
    public function test_business_logic_exception_logs_warning_rolls_back_and_skips_after_hook(string $type, string $surface, string $locale): void
    {
        App::setLocale($locale);
        $fixture = match ($type) {
            'sale_invoice' => $this->makeDocumentFixture($type, withItems: true, itemQty: 9.0),
            'sale_return' => $this->makeDocumentFixture($type, withItems: true, itemQty: 5.0),
            'purchase_invoice' => $this->makeDocumentFixture($type, withItems: false),
            'purchase_return' => $this->makeDocumentFixture($type, withItems: false),
        };
        $expectedExceptionClass = match ($type) {
            'sale_invoice' => InsufficientStockException::class,
            'sale_return' => SaleReturnException::class,
            'purchase_invoice' => PurchaseInvoiceException::class,
            'purchase_return' => PurchaseInvoiceException::class,
        };
        $expectedOrigin = $surface === 'table' ? $fixture['list_page'] : $fixture['view_page'];
        $startingStock = (float) $this->variant->fresh()->quantity;

        Log::spy();
        Exceptions::fake();

        $component = $this->callFinalizeAction($fixture, $surface)
            ->assertNotified(__("{$fixture['lang_file']}.finalize_failed"));

        $fresh = $fixture['record']->fresh();
        $this->assertSame($fixture['draft_status'], $fresh->status);
        $this->assertNull($fresh->finalized_at);
        $this->assertSame($startingStock, (float) $this->variant->fresh()->quantity);
        $this->assertSame(0, InventoryMovement::query()->count());

        if ($surface === 'view') {
            $component->assertSet('data.status', $fixture['draft_status']->value);
        }

        Exceptions::assertNothingReported();
        Log::shouldNotHaveReceived('error');
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Document operation rejected'
                && ($ctx['operation'] ?? null) === 'finalize'
                && ($ctx['document_type'] ?? null) === $fixture['record']::class
                && ($ctx['document_id'] ?? null) === $fixture['record']->getKey()
                && ($ctx['company_id'] ?? null) === $this->company->id
                && ($ctx['store_id'] ?? null) === $this->store->id
                && ($ctx['user_id'] ?? null) === $this->admin->id
                && ($ctx['origin'] ?? null) === $expectedOrigin
                && ($ctx['exception'] ?? null) === $expectedExceptionClass)
            ->once();
    }

    #[DataProvider('documentSurfacesProvider')]
    public function test_unexpected_throwable_reports_once_with_context_masks_message_and_rolls_back(string $type, string $surface): void
    {
        $fixture = $this->makeDocumentFixture($type, withItems: true, itemQty: 1.0);
        $expectedOrigin = $surface === 'table' ? $fixture['list_page'] : $fixture['view_page'];
        $secretMessage = 'SQLSTATE[40001]: secret deadlock failure';

        $mock = Mockery::mock($fixture['service_class'])->makePartial();
        $mock->shouldReceive($fixture['service_method'])->andThrow(new RuntimeException($secretMessage));
        $this->instance($fixture['service_class'], $mock);

        Context::flush();
        Log::spy();
        Exceptions::fake();
        session()->forget('filament.notifications');

        $component = $this->callFinalizeAction($fixture, $surface);

        $this->assertSame($fixture['draft_status'], $fixture['record']->fresh()->status);
        $this->assertSame(0, InventoryMovement::query()->count());
        if ($surface === 'view') {
            $component->assertSet('data.status', $fixture['draft_status']->value);
        }

        Exceptions::assertReported(RuntimeException::class);
        Log::shouldNotHaveReceived('error');
        $this->assertSame('finalize', Context::get('operation'));
        $this->assertSame($fixture['record']::class, Context::get('document_type'));
        $this->assertSame($fixture['record']->getKey(), Context::get('document_id'));
        $this->assertSame($expectedOrigin, Context::get('origin'));

        $notifications = array_values(session()->get('filament.notifications', []));
        $last = end($notifications);
        $this->assertSame(__("{$fixture['lang_file']}.finalize_failed"), $last['title'] ?? null);
        $this->assertSame(__('app.unexpected_error'), $last['body'] ?? null);
        $this->assertStringNotContainsString($secretMessage, (string) ($last['body'] ?? ''));
    }

    #[DataProvider('documentSurfacesProvider')]
    public function test_visibility_hides_action_for_finalized_records_and_unauthorized_users(string $type, string $surface): void
    {
        $fixture = $this->makeDocumentFixture($type, withItems: true, itemQty: 1.0);

        if ($surface === 'table') {
            Livewire::test($fixture['list_page'])
                ->assertActionVisible(TestAction::make('finalize')->table($fixture['record']));
        } else {
            Livewire::test($fixture['view_page'], ['record' => $fixture['record']->getKey()])
                ->assertActionVisible('finalize');
        }

        $fixture['record']->forceFill(['status' => $fixture['finalized_status']])->save();

        if ($surface === 'table') {
            Livewire::test($fixture['list_page'])
                ->assertActionHidden(TestAction::make('finalize')->table($fixture['record']));
        } else {
            Livewire::test($fixture['view_page'], ['record' => $fixture['record']->getKey()])
                ->assertActionHidden('finalize');
        }

        // User with view_any + view permissions only (no finalize permission)
        $draftFixture = $this->makeDocumentFixture($type, withItems: true, itemQty: 1.0);
        $viewerRole = Role::create([
            'name' => 'viewer-'.uniqid(),
            'company_id' => $this->company->id,
            'guard_name' => 'web',
        ]);
        $viewAnyPermission = str_replace('finalize_', 'view_any_', $fixture['permission']);
        $viewPermission = str_replace('finalize_', 'view_', $fixture['permission']);
        $viewerRole->givePermissionTo([$viewAnyPermission, $viewPermission]);

        $viewer = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $viewer->assignRole($viewerRole);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($viewer);

        if ($surface === 'table') {
            Livewire::test($draftFixture['list_page'])
                ->assertActionHidden(TestAction::make('finalize')->table($draftFixture['record']));
        } else {
            Livewire::test($draftFixture['view_page'], ['record' => $draftFixture['record']->getKey()])
                ->assertActionHidden('finalize');
        }
    }

    public function test_base_context_keys_cannot_be_overwritten_by_exception_context(): void
    {
        $fixture = $this->makeDocumentFixture('sale_invoice');
        $spoofed = (new class('Spoofed title', 'Spoofed body') extends BusinessLogicException {})
            ->withContext([
                'document_id' => 999999,
                'operation' => 'spoofed_operation',
                'origin' => 'spoofed_origin',
                'custom_detail' => 'preserved_value',
            ]);

        $mock = Mockery::mock(SaleInvoiceService::class)->makePartial();
        $mock->shouldReceive('finalize')->andThrow($spoofed);
        $this->instance(SaleInvoiceService::class, $mock);

        Log::spy();

        Livewire::test(ViewSaleInvoice::class, ['record' => $fixture['record']->getKey()])
            ->callAction('finalize');

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $msg, array $ctx): bool => $msg === 'Document operation rejected'
                && ($ctx['document_id'] ?? null) === $fixture['record']->getKey()
                && ($ctx['operation'] ?? null) === 'finalize'
                && ($ctx['origin'] ?? null) === ViewSaleInvoice::class
                && ($ctx['custom_detail'] ?? null) === 'preserved_value')
            ->once();
    }

    public function test_missing_using_throws_logic_exception_without_swallowing_into_toast(): void
    {
        $fixture = $this->makeDocumentFixture('sale_invoice');
        $host = new class($fixture['record']) extends Component implements HasActions, HasSchemas
        {
            use InteractsWithActions;
            use InteractsWithSchemas;

            public SaleInvoice $record;

            public function mount(SaleInvoice $record): void
            {
                $this->record = $record;
            }

            public function bareFinalizeAction(): FinalizeDocumentAction
            {
                return FinalizeDocumentAction::make('bareFinalize')
                    ->record($this->record);
            }

            public function render(): string
            {
                return '<div></div>';
            }
        };

        Log::spy();
        session()->forget('filament.notifications');

        try {
            Livewire::test($host::class, ['record' => $fixture['record']])
                ->callAction('bareFinalize');
            $this->fail('Expected LogicException to surface when using() is omitted.');
        } catch (LogicException $e) {
            $this->assertSame('FinalizeDocumentAction requires using().', $e->getMessage());
        }

        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
        $this->assertEmpty(session()->get('filament.notifications', []));
    }

    public function test_halt_cancel_and_authorization_exceptions_pass_through_untouched(): void
    {
        $fixture = $this->makeDocumentFixture('sale_invoice');

        $host = new class($fixture['record']) extends Component implements HasActions, HasSchemas
        {
            use InteractsWithActions;
            use InteractsWithSchemas;

            public SaleInvoice $record;

            public string $mode = 'halt';

            public function mount(SaleInvoice $record, string $mode = 'halt'): void
            {
                $this->record = $record;
                $this->mode = $mode;
            }

            public function probeAction(): FinalizeDocumentAction
            {
                return FinalizeDocumentAction::make('probe')
                    ->record($this->record)
                    ->using(function (): void {
                        match ($this->mode) {
                            'halt' => throw (new Halt)->rollBackDatabaseTransaction(false),
                            'cancel' => throw new Cancel,
                            'auth' => throw new AuthorizationException('Custom 403'),
                        };
                    });
            }

            public function render(): string
            {
                return '<div></div>';
            }
        };

        Exceptions::fake();
        Log::spy();
        session()->forget('filament.notifications');

        Livewire::test($host::class, ['record' => $fixture['record'], 'mode' => 'halt'])
            ->callAction('probe');

        Livewire::test($host::class, ['record' => $fixture['record'], 'mode' => 'cancel'])
            ->callAction('probe');

        Exceptions::assertNothingReported();

        Livewire::test($host::class, ['record' => $fixture['record'], 'mode' => 'auth'])
            ->callAction('probe')
            ->assertForbidden();

        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
        $this->assertEmpty(session()->get('filament.notifications', []));
    }

    public function test_spl_invalid_argument_exception_inside_using_is_caught_masked_and_rolled_back(): void
    {
        $fixture = $this->makeDocumentFixture('sale_invoice');
        $secretError = 'Internal SPL invariant broken';

        $mock = Mockery::mock(SaleInvoiceService::class)->makePartial();
        $mock->shouldReceive('finalize')->andThrow(new InvalidArgumentException($secretError));
        $this->instance(SaleInvoiceService::class, $mock);

        Context::flush();
        Exceptions::fake();
        Log::spy();
        session()->forget('filament.notifications');

        Livewire::test(ViewSaleInvoice::class, ['record' => $fixture['record']->getKey()])
            ->callAction('finalize');

        $this->assertSame(SaleInvoiceStatus::Draft, $fixture['record']->fresh()->status);
        Exceptions::assertReported(InvalidArgumentException::class);
        Log::shouldNotHaveReceived('error');
        $notifications = array_values(session()->get('filament.notifications', []));
        $last = end($notifications);
        $this->assertSame(__('sale_invoice.finalize_failed'), $last['title'] ?? null);
        $this->assertSame(__('app.unexpected_error'), $last['body'] ?? null);
        $this->assertStringNotContainsString($secretError, (string) ($last['body'] ?? ''));
    }

    public function test_default_failure_title_falls_back_to_app_operation_failed(): void
    {
        $fixture = $this->makeDocumentFixture('sale_invoice');
        $host = new class($fixture['record']) extends Component implements HasActions, HasSchemas
        {
            use InteractsWithActions;
            use InteractsWithSchemas;

            public SaleInvoice $record;

            public function mount(SaleInvoice $record): void
            {
                $this->record = $record;
            }

            public function defaultTitleAction(): FinalizeDocumentAction
            {
                return FinalizeDocumentAction::make('defaultTitle')
                    ->record($this->record)
                    ->using(fn () => throw SaleInvoiceException::noItemsOrExtras());
            }

            public function render(): string
            {
                return '<div></div>';
            }
        };

        session()->forget('filament.notifications');

        Livewire::test($host::class, ['record' => $fixture['record']])
            ->callAction('defaultTitle');

        $notifications = array_values(session()->get('filament.notifications', []));
        $last = end($notifications);
        $this->assertSame(__('app.operation_failed'), $last['title'] ?? null);
        $this->assertSame(SaleInvoiceException::noItemsOrExtras()->getMessage(), $last['body'] ?? null);
    }

    public function test_default_success_title_falls_back_to_app_finalized_successfully(): void
    {
        $fixture = $this->makeDocumentFixture('sale_invoice');
        $host = new class($fixture['record']) extends Component implements HasActions, HasSchemas
        {
            use InteractsWithActions;
            use InteractsWithSchemas;

            public SaleInvoice $record;

            public function mount(SaleInvoice $record): void
            {
                $this->record = $record;
            }

            public function defaultSuccessAction(): FinalizeDocumentAction
            {
                return FinalizeDocumentAction::make('defaultSuccess')
                    ->record($this->record)
                    ->using(fn () => null);
            }

            public function silentSuccessAction(): FinalizeDocumentAction
            {
                return FinalizeDocumentAction::make('silentSuccess')
                    ->record($this->record)
                    ->successNotification(null)
                    ->using(fn () => null);
            }

            public function render(): string
            {
                return '<div></div>';
            }
        };

        foreach (['en', 'ar'] as $locale) {
            App::setLocale($locale);
            session()->forget('filament.notifications');

            Livewire::test($host::class, ['record' => $fixture['record']])
                ->callAction('defaultSuccess');

            $notifications = array_values(session()->get('filament.notifications', []));
            $this->assertCount(1, $notifications);
            $this->assertSame(__('app.finalized_successfully'), $notifications[0]['title'] ?? null);
            $this->assertSame('success', $notifications[0]['status'] ?? null);
        }

        session()->forget('filament.notifications');

        Livewire::test($host::class, ['record' => $fixture['record']])
            ->callAction('silentSuccess');

        $this->assertEmpty(session()->get('filament.notifications', []));
    }
}
