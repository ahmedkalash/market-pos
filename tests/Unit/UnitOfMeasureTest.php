<?php

namespace Tests\Unit;

use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use App\Services\UnitOfMeasureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class UnitOfMeasureTest extends TestCase
{
    use RefreshDatabase;

    public function test_integer_only_uom_resets_allowed_decimals_to_zero_on_save(): void
    {
        $company = Company::factory()->create();
        $store = Store::factory()->create(['company_id' => $company->id]);

        $uom = UnitOfMeasure::create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'name_en' => 'Piece',
            'name_ar' => 'قطعة',
            'abbreviation_en' => 'Pcs',
            'abbreviation_ar' => 'قطعة',
            'allow_decimals' => false,
            'allowed_decimals' => 3,
        ]);

        $this->assertFalse($uom->allow_decimals);
        $this->assertSame(0, $uom->allowed_decimals);
        $this->assertSame(0, $uom->getEffectiveAllowedDecimals());
    }

    public function test_decimal_uom_rejects_allowed_decimals_below_one(): void
    {
        $company = Company::factory()->create();
        $store = Store::factory()->create(['company_id' => $company->id]);

        $this->expectException(InvalidArgumentException::class);

        UnitOfMeasure::create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'name_en' => 'Kilogram',
            'name_ar' => 'كيلوجرام',
            'abbreviation_en' => 'KG',
            'abbreviation_ar' => 'كجم',
            'allow_decimals' => true,
            'allowed_decimals' => 0,
        ]);
    }

    public function test_decimal_uom_rejects_allowed_decimals_above_max(): void
    {
        $company = Company::factory()->create();
        $store = Store::factory()->create(['company_id' => $company->id]);

        $this->expectException(InvalidArgumentException::class);

        UnitOfMeasure::create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'name_en' => 'Gold Gram',
            'name_ar' => 'جرام ذهب',
            'abbreviation_en' => 'g',
            'abbreviation_ar' => 'جم',
            'allow_decimals' => true,
            'allowed_decimals' => 6,
        ]);
    }

    public function test_decimal_uom_persists_valid_allowed_decimals(): void
    {
        $company = Company::factory()->create();
        $store = Store::factory()->create(['company_id' => $company->id]);

        $uomMeter = UnitOfMeasure::create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'name_en' => 'Meter',
            'name_ar' => 'متر',
            'abbreviation_en' => 'm',
            'abbreviation_ar' => 'م',
            'allow_decimals' => true,
            'allowed_decimals' => 2,
        ]);

        $this->assertTrue($uomMeter->allow_decimals);
        $this->assertSame(2, $uomMeter->allowed_decimals);
        $this->assertSame(2, $uomMeter->getEffectiveAllowedDecimals());
    }

    public function test_factory_states_produce_valid_decimal_and_integer_uoms(): void
    {
        $decimalUom = UnitOfMeasure::factory()->allowingDecimals(2)->create();
        $integerUom = UnitOfMeasure::factory()->integerOnly()->create();

        $this->assertTrue($decimalUom->allow_decimals);
        $this->assertSame(2, $decimalUom->allowed_decimals);

        $this->assertFalse($integerUom->allow_decimals);
        $this->assertSame(0, $integerUom->allowed_decimals);
    }

    public function test_shared_quantity_validation_and_step_helpers_enforce_uom_rules(): void
    {
        $company = Company::factory()->create();
        $store = Store::factory()->create(['company_id' => $company->id]);
        $category = ProductCategory::factory()->create(['company_id' => $company->id, 'store_id' => $store->id]);
        $taxClass = TaxClass::factory()->create(['company_id' => $company->id]);
        $product = Product::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'category_id' => $category->id,
            'tax_class_id' => $taxClass->id,
        ]);

        $pieceUom = UnitOfMeasure::factory()->integerOnly()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'name_en' => 'Piece',
        ]);
        $meterUom = UnitOfMeasure::factory()->allowingDecimals(2)->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'name_en' => 'Meter',
        ]);

        $pieceVariant = ProductVariant::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'uom_id' => $pieceUom->id,
        ]);
        $meterVariant = ProductVariant::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'uom_id' => $meterUom->id,
        ]);

        $service = UnitOfMeasureService::make();

        $this->assertSame('1', $service->quantityStepForVariant($pieceVariant->id));
        $this->assertSame('0.01', $service->quantityStepForVariant($meterVariant->id));
        $this->assertSame('any', $service->quantityStepForVariant(null));

        $pieceRule = $service->quantityRuleForVariant($pieceVariant->id);
        $pieceFail = null;
        $pieceRule('quantity', 1.5, static function (string $msg) use (&$pieceFail): void {
            $pieceFail = $msg;
        });
        $this->assertNotNull($pieceFail);

        $piecePass = null;
        $pieceRule('quantity', 2, static function (string $msg) use (&$piecePass): void {
            $piecePass = $msg;
        });
        $this->assertNull($piecePass);

        $meterRule = $service->quantityRuleForVariant($meterVariant->id);
        $meterFail = null;
        $meterRule('quantity', 1.125, static function (string $msg) use (&$meterFail): void {
            $meterFail = $msg;
        });
        $this->assertNotNull($meterFail);

        $meterPass = null;
        $meterRule('quantity', 1.25, static function (string $msg) use (&$meterPass): void {
            $meterPass = $msg;
        });
        $this->assertNull($meterPass);
    }
}
