<?php

namespace Tests\Feature;

use App\Exceptions\CashShiftException;
use App\Exceptions\DraftInvoiceUnavailableException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\PurchaseInvoiceException;
use App\Exceptions\SaleInvoiceException;
use App\Exceptions\SaleReturnException;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Models\User;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class BusinessLogicExceptionHandlerTest extends TestCase
{
    use RefreshDatabase;

    public function test_exception_handler_marks_business_logic_exceptions_non_reportable_and_runtime_exceptions_reportable(): void
    {
        $handler = app(ExceptionHandler::class);

        $company = Company::factory()->create();
        $store = Store::factory()->create(['company_id' => $company->id]);
        $category = ProductCategory::factory()->create(['company_id' => $company->id, 'store_id' => $store->id]);
        $tax = TaxClass::factory()->create(['company_id' => $company->id]);
        $uom = UnitOfMeasure::factory()->create(['company_id' => $company->id, 'store_id' => $store->id]);
        $product = Product::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'category_id' => $category->id,
            'tax_class_id' => $tax->id,
        ]);
        $variant = ProductVariant::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
        ]);

        $this->assertFalse($handler->shouldReport(SaleInvoiceException::noItemsOrExtras()));
        $this->assertFalse($handler->shouldReport(PurchaseInvoiceException::invoiceNoItemsOrExtras()));
        $this->assertFalse($handler->shouldReport(SaleReturnException::noItemsOrExtras()));
        $this->assertFalse($handler->shouldReport(CashShiftException::openShiftRequired()));
        $this->assertFalse($handler->shouldReport(DraftInvoiceUnavailableException::alreadySettled()));
        $this->assertFalse($handler->shouldReport(new InsufficientStockException($variant, 5, 1)));

        $this->assertTrue($handler->shouldReport(new RuntimeException('Unexpected infrastructure failure')));
    }

    public function test_json_requests_render_business_logic_exception_as_422_rpc_envelope_without_error_logging(): void
    {
        Route::post('/_testing/business-logic-json', static function (): never {
            throw SaleInvoiceException::noItemsOrExtras();
        });

        Log::shouldReceive('error')->never();

        $response = $this->postJson('/_testing/business-logic-json');

        $response->assertStatus(422)
            ->assertExactJson([
                'success' => false,
                'data' => null,
                'message' => __('sale_invoice.no_items_or_extras'),
                'errors' => [],
            ]);
    }

    public function test_unexpected_runtime_exception_includes_authenticated_tenant_context_when_reported(): void
    {
        $company = Company::factory()->create();
        $store = Store::factory()->create(['company_id' => $company->id]);
        $user = User::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context) use ($company, $store, $user): bool {
                return str_contains($message, 'Database connection lost')
                    && ($context['company_id'] ?? null) === $company->id
                    && ($context['store_id'] ?? null) === $store->id
                    && ($context['user_id'] ?? null) === $user->id;
            });

        report(new RuntimeException('Database connection lost'));
    }

    public function test_json_requests_render_all_concrete_business_logic_subclasses_as_422_rpc_envelopes(): void
    {
        $company = Company::factory()->create();
        $store = Store::factory()->create(['company_id' => $company->id]);
        $category = ProductCategory::factory()->create(['company_id' => $company->id, 'store_id' => $store->id]);
        $tax = TaxClass::factory()->create(['company_id' => $company->id]);
        $uom = UnitOfMeasure::factory()->create(['company_id' => $company->id, 'store_id' => $store->id]);
        $product = Product::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'category_id' => $category->id,
            'tax_class_id' => $tax->id,
        ]);
        $variant = ProductVariant::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
        ]);

        $exceptions = [
            'cash-shift' => CashShiftException::openShiftRequired(),
            'draft' => DraftInvoiceUnavailableException::alreadySettled(),
            'stock' => new InsufficientStockException($variant, 10, 2),
            'purchase' => PurchaseInvoiceException::invoiceNoItemsOrExtras(),
            'sale-return' => SaleReturnException::refundMethodRequired(),
        ];

        Log::shouldReceive('error')->never();

        foreach ($exceptions as $slug => $exception) {
            Route::post("/_testing/business-logic-json/{$slug}", static function () use ($exception): never {
                throw $exception;
            });

            $this->postJson("/_testing/business-logic-json/{$slug}")
                ->assertStatus(422)
                ->assertExactJson([
                    'success' => false,
                    'data' => null,
                    'message' => $exception->getMessage(),
                    'errors' => [],
                ]);
        }
    }

    public function test_non_json_web_requests_do_not_force_json_422_and_suppress_error_logging(): void
    {
        Route::get('/_testing/business-logic-web', static function (): never {
            throw CashShiftException::openShiftRequired();
        });

        Log::shouldReceive('error')->never();

        $response = $this->get('/_testing/business-logic-web');

        $this->assertNotSame(422, $response->getStatusCode());
        $this->assertStringNotContainsString(
            'application/json',
            strtolower((string) $response->headers->get('Content-Type'))
        );
    }

    public function test_exception_context_omits_null_store_id_for_company_level_user_and_returns_empty_for_guests(): void
    {
        $company = Company::factory()->create();
        $companyAdmin = User::factory()->create([
            'company_id' => $company->id,
            'store_id' => null,
            'is_active' => true,
        ]);

        $this->actingAs($companyAdmin);

        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context) use ($company, $companyAdmin): bool {
                return str_contains($message, 'Company-level unexpected failure')
                    && ($context['company_id'] ?? null) === $company->id
                    && ($context['user_id'] ?? null) === $companyAdmin->id
                    && ! array_key_exists('store_id', $context);
            });

        report(new RuntimeException('Company-level unexpected failure'));

        auth()->logout();

        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context): bool {
                return str_contains($message, 'Guest failure')
                    && ! array_key_exists('company_id', $context)
                    && ! array_key_exists('store_id', $context)
                    && ! array_key_exists('user_id', $context);
            });

        report(new RuntimeException('Guest failure'));
    }

    public function test_super_admin_context_includes_only_user_id_and_omits_null_tenant_keys(): void
    {
        $superAdmin = User::factory()->create([
            'company_id' => null,
            'store_id' => null,
            'is_active' => true,
        ]);

        $this->actingAs($superAdmin);

        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context) use ($superAdmin): bool {
                return str_contains($message, 'Super admin infrastructure error')
                    && ($context['user_id'] ?? null) === $superAdmin->id
                    && ! array_key_exists('company_id', $context)
                    && ! array_key_exists('store_id', $context);
            });

        report(new RuntimeException('Super admin infrastructure error'));
    }

    public function test_unexpected_runtime_exception_on_json_route_returns_500_and_still_reports(): void
    {
        $company = Company::factory()->create();
        $store = Store::factory()->create(['company_id' => $company->id]);
        $user = User::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Route::post('/_testing/runtime-json', static function (): never {
            throw new RuntimeException('Internal SQL connection pool exhausted');
        });

        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context) use ($company, $store, $user): bool {
                return str_contains($message, 'Internal SQL connection pool exhausted')
                    && ($context['company_id'] ?? null) === $company->id
                    && ($context['store_id'] ?? null) === $store->id
                    && ($context['user_id'] ?? null) === $user->id;
            });

        $this->postJson('/_testing/runtime-json')->assertStatus(500);
    }

    public function test_json_422_render_localizes_arabic_and_excludes_internal_context_ids(): void
    {
        $originalLocale = app()->getLocale();
        app()->setLocale('ar');

        try {
            $saleWrongStore = SaleInvoiceException::variantWrongStore(9999, 8888);
            $purchaseWrongStore = PurchaseInvoiceException::returnVariantWrongStore(7777, 6666);

            Route::post('/_testing/ar-sale-wrong-store', static fn () => throw $saleWrongStore);
            Route::post('/_testing/ar-purchase-wrong-store', static fn () => throw $purchaseWrongStore);

            Log::shouldReceive('error')->never();

            $saleResponse = $this->postJson('/_testing/ar-sale-wrong-store');
            $saleResponse->assertStatus(422)
                ->assertExactJson([
                    'success' => false,
                    'data' => null,
                    'message' => __('sale_invoice.product_wrong_store'),
                    'errors' => [],
                ]);
            $this->assertStringNotContainsString('9999', (string) $saleResponse->getContent());
            $this->assertStringNotContainsString('8888', (string) $saleResponse->getContent());

            $purchaseResponse = $this->postJson('/_testing/ar-purchase-wrong-store');
            $purchaseResponse->assertStatus(422)
                ->assertExactJson([
                    'success' => false,
                    'data' => null,
                    'message' => __('purchase_return.product_wrong_store'),
                    'errors' => [],
                ]);
            $this->assertStringNotContainsString('7777', (string) $purchaseResponse->getContent());
            $this->assertStringNotContainsString('6666', (string) $purchaseResponse->getContent());
        } finally {
            app()->setLocale($originalLocale);
        }
    }

    public function test_direct_report_calls_on_every_business_logic_subclass_emit_zero_error_logs(): void
    {
        $company = Company::factory()->create();
        $store = Store::factory()->create(['company_id' => $company->id]);
        $category = ProductCategory::factory()->create(['company_id' => $company->id, 'store_id' => $store->id]);
        $tax = TaxClass::factory()->create(['company_id' => $company->id]);
        $uom = UnitOfMeasure::factory()->create(['company_id' => $company->id, 'store_id' => $store->id]);
        $product = Product::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'category_id' => $category->id,
            'tax_class_id' => $tax->id,
        ]);
        $variant = ProductVariant::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'uom_id' => $uom->id,
        ]);

        Log::shouldReceive('error')->never();
        Log::shouldReceive('warning')->never();

        report(SaleInvoiceException::noItemsOrExtras());
        report(PurchaseInvoiceException::invoiceNoItemsOrExtras());
        report(SaleReturnException::noItemsOrExtras());
        report(CashShiftException::openShiftRequired());
        report(DraftInvoiceUnavailableException::alreadySettled());
        report(new InsufficientStockException($variant, 5, 1));

        $this->addToAssertionCount(1);
    }

    public function test_get_json_and_xmlhttprequest_headers_also_trigger_422_rpc_envelope(): void
    {
        Route::get('/_testing/business-logic-ajax', static function (): never {
            throw CashShiftException::shiftAlreadyClosed();
        });

        Log::shouldReceive('error')->never();

        $expected = [
            'success' => false,
            'data' => null,
            'message' => __('cash_shift.shift_already_closed'),
            'errors' => [],
        ];

        $this->getJson('/_testing/business-logic-ajax')
            ->assertStatus(422)
            ->assertExactJson($expected);

        $this->get('/_testing/business-logic-ajax', [
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => '*/*',
        ])
            ->assertStatus(422)
            ->assertExactJson($expected);

        $htmlResponse = $this->get('/_testing/business-logic-ajax', [
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'text/html',
        ]);
        $this->assertNotSame(422, $htmlResponse->getStatusCode());
        $this->assertStringNotContainsString(
            'application/json',
            strtolower((string) $htmlResponse->headers->get('Content-Type'))
        );
    }
}
