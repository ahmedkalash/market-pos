<?php

namespace Tests\Feature\Invoices;

use App\Enums\InvoiceType;
use App\Enums\PurchaseInvoiceStatus;
use App\Enums\PurchaseReturnStatus;
use App\Enums\Roles;
use App\Enums\SaleReturnStatus;
use App\Filament\Pages\CompanySettingsPage;
use App\Models\Company;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Models\SaleInvoice;
use App\Models\SaleReturnInvoice;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Forms\Components\FileUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ThermalReceiptDisplaySettingsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Store $store;

    private User $companyAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create([
            'is_active' => true,
            'logo' => 'logos/company-logo.png',
            'address' => 'HQ Cairo Tower',
            'receipt_show_logo' => true,
            'receipt_show_address' => true,
        ]);

        Storage::disk('public')->put('logos/company-logo.png', 'fake-png-content');

        $this->store = Store::factory()->create([
            'company_id' => $this->company->id,
            'name_en' => 'Downtown Branch',
            'name_ar' => 'فرع وسط البلد',
            'address' => '15 Talaat Harb St, Cairo',
            'receipt_header' => 'Welcome to our store',
            'receipt_footer' => 'Thank you for shopping',
            'receipt_show_logo' => true,
            'receipt_show_address' => true,
        ]);

        setPermissionsTeamId($this->company->id);

        $role = Role::firstOrCreate([
            'name' => Roles::COMPANY_ADMIN->value,
            'company_id' => $this->company->id,
            'guard_name' => 'web',
        ]);
        $role->syncPermissions([
            'view_sale_invoice',
            'view_sale_return',
            'view_purchase_invoice',
            'view_purchase_return',
            'update_setting',
        ]);

        $this->companyAdmin = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => null,
            'is_active' => true,
        ]);
        $this->companyAdmin->assignRole($role);
    }

    public function test_receipt_shows_company_logo_when_store_toggle_is_enabled_and_file_exists(): void
    {
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $expectedUrl = Storage::disk('public')->url('logos/company-logo.png');

        $response = $this->actingAs($this->companyAdmin)->get(route('invoice.print', [
            'type' => InvoiceType::SaleInvoice->value,
            'id' => $invoice->id,
        ]));

        $response->assertOk();
        $response->assertViewHas('logoUrl', $expectedUrl);
        $response->assertSee(
            '<img src="'.e($expectedUrl).'" alt="'.e($this->store->name).'" class="logo">',
            false
        );
    }

    public function test_receipt_hides_logo_when_store_toggle_is_disabled_even_if_company_toggle_is_enabled(): void
    {
        $this->company->update(['receipt_show_logo' => true]);
        $this->store->update(['receipt_show_logo' => false]);

        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $response = $this->actingAs($this->companyAdmin)->get(route('invoice.print', [
            'type' => InvoiceType::SaleInvoice->value,
            'id' => $invoice->id,
        ]));

        $response->assertOk();
        $response->assertViewHas('logoUrl', null);
        $response->assertDontSee('<img', false);
    }

    public function test_receipt_omits_logo_when_company_logo_is_null_or_whitespace(): void
    {
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        foreach ([null, '   '] as $logoValue) {
            $this->company->update(['logo' => $logoValue]);

            $response = $this->actingAs($this->companyAdmin)->get(route('invoice.print', [
                'type' => InvoiceType::SaleInvoice->value,
                'id' => $invoice->id,
            ]));

            $response->assertOk();
            $response->assertViewHas('logoUrl', null);
            $response->assertDontSee('<img', false);
        }
    }

    public function test_receipt_omits_logo_when_logo_file_is_missing_from_public_disk(): void
    {
        $this->company->update(['logo' => 'logos/missing.png']);

        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $response = $this->actingAs($this->companyAdmin)->get(route('invoice.print', [
            'type' => InvoiceType::SaleInvoice->value,
            'id' => $invoice->id,
        ]));

        $response->assertOk();
        $response->assertViewHas('logoUrl', null);
        $response->assertDontSee('<img', false);
    }

    public function test_receipt_shows_store_address_when_store_toggle_is_enabled(): void
    {
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $response = $this->actingAs($this->companyAdmin)->get(route('invoice.print', [
            'type' => InvoiceType::SaleInvoice->value,
            'id' => $invoice->id,
        ]));

        $response->assertOk();
        $response->assertViewHas('receiptAddress', '15 Talaat Harb St, Cairo');
        $response->assertSee('class="receipt-address"', false);
        $response->assertSee('15 Talaat Harb St, Cairo');
    }

    public function test_receipt_escapes_html_and_preserves_newlines_in_store_address(): void
    {
        $this->store->update([
            'address' => "Line 1 <script>alert(\"xss\")</script>\nLine 2 Cairo",
        ]);

        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $response = $this->actingAs($this->companyAdmin)->get(route('invoice.print', [
            'type' => InvoiceType::SaleInvoice->value,
            'id' => $invoice->id,
        ]));

        $response->assertOk();
        $response->assertDontSee('<script>alert("xss")</script>', false);
        $response->assertSee(nl2br(e("Line 1 <script>alert(\"xss\")</script>\nLine 2 Cairo")), false);
    }

    public function test_receipt_hides_store_address_when_store_toggle_is_disabled_even_if_company_toggle_is_enabled(): void
    {
        $this->company->update(['receipt_show_address' => true]);
        $this->store->update(['receipt_show_address' => false]);

        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $response = $this->actingAs($this->companyAdmin)->get(route('invoice.print', [
            'type' => InvoiceType::SaleInvoice->value,
            'id' => $invoice->id,
        ]));

        $response->assertOk();
        $response->assertViewHas('receiptAddress', null);
        $response->assertDontSee('class="receipt-address"', false);
        $response->assertDontSee('15 Talaat Harb St, Cairo');
    }

    public function test_receipt_omits_address_when_store_address_is_null_or_whitespace_without_falling_back_to_company_address(): void
    {
        $this->company->update(['address' => 'HQ Cairo Tower']);

        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        foreach ([null, '   '] as $addressValue) {
            $this->store->update([
                'address' => $addressValue,
                'receipt_show_address' => true,
            ]);

            $response = $this->actingAs($this->companyAdmin)->get(route('invoice.print', [
                'type' => InvoiceType::SaleInvoice->value,
                'id' => $invoice->id,
            ]));

            $response->assertOk();
            $response->assertViewHas('receiptAddress', null);
            $response->assertDontSee('class="receipt-address"', false);
            $response->assertDontSee('HQ Cairo Tower');
        }
    }

    public function test_receipt_handles_both_toggles_enabled_and_both_disabled_alongside_header_and_footer(): void
    {
        $invoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $enabledResponse = $this->actingAs($this->companyAdmin)->get(route('invoice.print', [
            'type' => InvoiceType::SaleInvoice->value,
            'id' => $invoice->id,
        ]));

        $enabledResponse->assertOk();
        $enabledResponse->assertSee('<img', false);
        $enabledResponse->assertSee('15 Talaat Harb St, Cairo');
        $enabledResponse->assertSee($this->store->name);
        $enabledResponse->assertSee('Welcome to our store');
        $enabledResponse->assertSee('Thank you for shopping');

        $this->store->update([
            'receipt_show_logo' => false,
            'receipt_show_address' => false,
        ]);

        $disabledResponse = $this->actingAs($this->companyAdmin)->get(route('invoice.print', [
            'type' => InvoiceType::SaleInvoice->value,
            'id' => $invoice->id,
        ]));

        $disabledResponse->assertOk();
        $disabledResponse->assertDontSee('<img', false);
        $disabledResponse->assertDontSee('15 Talaat Harb St, Cairo');
        $disabledResponse->assertSee($this->store->name);
        $disabledResponse->assertSee('Welcome to our store');
        $disabledResponse->assertSee('Thank you for shopping');
    }

    public function test_logo_and_address_toggles_apply_across_all_four_printable_document_types(): void
    {
        $saleInvoice = SaleInvoice::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
        ]);

        $saleReturn = SaleReturnInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'original_invoice_id' => $saleInvoice->id,
            'return_number' => 'SR-TEST-0001',
            'status' => SaleReturnStatus::Draft,
            'return_reason' => 'Damaged',
            'returned_at' => now(),
        ]);

        $vendor = Vendor::create([
            'company_id' => $this->company->id,
            'name' => 'Receipt Test Vendor',
            'is_active' => true,
        ]);

        $purchaseInvoice = PurchaseInvoice::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $vendor->id,
            'invoice_number' => 'PI-TEST-0001',
            'status' => PurchaseInvoiceStatus::Draft,
            'received_at' => now(),
        ]);

        $purchaseReturn = PurchaseReturn::create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'vendor_id' => $vendor->id,
            'original_invoice_id' => $purchaseInvoice->id,
            'return_number' => 'PR-TEST-0001',
            'status' => PurchaseReturnStatus::Draft,
            'return_reason' => 'Wrong item',
            'returned_at' => now(),
        ]);

        $documents = [
            [InvoiceType::SaleInvoice->value, $saleInvoice->id],
            [InvoiceType::SaleReturn->value, $saleReturn->id],
            [InvoiceType::PurchaseInvoice->value, $purchaseInvoice->id],
            [InvoiceType::PurchaseReturn->value, $purchaseReturn->id],
        ];

        $expectedLogoUrl = Storage::disk('public')->url('logos/company-logo.png');

        $this->store->update([
            'receipt_show_logo' => true,
            'receipt_show_address' => true,
        ]);

        foreach ($documents as [$type, $id]) {
            $response = $this->actingAs($this->companyAdmin)->get(route('invoice.print', [
                'type' => $type,
                'id' => $id,
            ]));

            $response->assertOk();
            $response->assertViewHas('logoUrl', $expectedLogoUrl);
            $response->assertViewHas('receiptAddress', '15 Talaat Harb St, Cairo');
            $response->assertSee('class="logo"', false);
            $response->assertSee('15 Talaat Harb St, Cairo');
        }

        $this->store->update([
            'receipt_show_logo' => false,
            'receipt_show_address' => false,
        ]);

        foreach ($documents as [$type, $id]) {
            $response = $this->actingAs($this->companyAdmin)->get(route('invoice.print', [
                'type' => $type,
                'id' => $id,
            ]));

            $response->assertOk();
            $response->assertViewHas('logoUrl', null);
            $response->assertViewHas('receiptAddress', null);
            $response->assertDontSee('<img', false);
            $response->assertDontSee('15 Talaat Harb St, Cairo');
        }
    }

    public function test_company_settings_logo_upload_uses_public_disk_and_public_visibility(): void
    {
        $this->actingAs($this->companyAdmin);

        $livewire = Livewire::test(CompanySettingsPage::class);

        $logoField = $livewire->instance()->form->getComponent('logo');

        $this->assertInstanceOf(FileUpload::class, $logoField);
        $this->assertSame('public', $logoField->getDiskName());
        $this->assertSame('public', $logoField->getVisibility());
    }
}
