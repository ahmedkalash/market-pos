<?php

namespace Tests\Unit\Models\Concerns;

use App\Models\Attribute;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Concerns\HasLocalizedName;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\TaxClass;
use App\Models\UnitOfMeasure;
use Illuminate\Support\Facades\App;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HasLocalizedNameTest extends TestCase
{
    private string $originalLocale;

    private bool $originalBilingual;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalLocale = App::getLocale();
        $this->originalBilingual = (bool) config('app.bilingual_enabled', false);
    }

    protected function tearDown(): void
    {
        config()->set('app.bilingual_enabled', $this->originalBilingual);
        App::setLocale($this->originalLocale);

        parent::tearDown();
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function localizedModelProvider(): array
    {
        return [
            'Company' => [Company::class],
            'Store' => [Store::class],
            'ProductCategory' => [ProductCategory::class],
            'UnitOfMeasure' => [UnitOfMeasure::class],
            'Product' => [Product::class],
            'ProductVariant' => [ProductVariant::class],
            'Brand' => [Brand::class],
            'Attribute' => [Attribute::class],
            'TaxClass' => [TaxClass::class],
            'Plan' => [Plan::class],
        ];
    }

    /**
     * @param  class-string  $modelClass
     */
    #[DataProvider('localizedModelProvider')]
    public function test_model_uses_has_localized_name_trait(string $modelClass): void
    {
        $traits = class_uses_recursive($modelClass);

        $this->assertArrayHasKey(
            HasLocalizedName::class,
            $traits,
            "Expected {$modelClass} to use ".HasLocalizedName::class,
        );
    }

    /**
     * @param  class-string  $modelClass
     */
    #[DataProvider('localizedModelProvider')]
    public function test_v1_mode_always_prefers_arabic_with_fallback(string $modelClass): void
    {
        config()->set('app.bilingual_enabled', false);
        App::setLocale('en');

        $both = new $modelClass(['name_ar' => 'اسم عربي', 'name_en' => 'English Name']);
        $this->assertSame('اسم عربي', $both->name);

        $enOnly = new $modelClass(['name_ar' => null, 'name_en' => 'Fallback English']);
        $this->assertSame('Fallback English', $enOnly->name);

        $arOnly = new $modelClass(['name_ar' => 'عربي فقط', 'name_en' => null]);
        $this->assertSame('عربي فقط', $arOnly->name);

        $neither = new $modelClass(['name_ar' => null, 'name_en' => null]);
        $this->assertSame('', $neither->name);
    }

    /**
     * @param  class-string  $modelClass
     */
    #[DataProvider('localizedModelProvider')]
    public function test_v2_bilingual_mode_follows_active_locale_with_bidirectional_fallback(string $modelClass): void
    {
        config()->set('app.bilingual_enabled', true);

        $both = new $modelClass(['name_ar' => 'الاسم العربي', 'name_en' => 'English Label']);
        $arOnly = new $modelClass(['name_ar' => 'عربي فقط', 'name_en' => null]);
        $enOnly = new $modelClass(['name_ar' => null, 'name_en' => 'English Only']);
        $neither = new $modelClass(['name_ar' => null, 'name_en' => null]);

        App::setLocale('en');
        $this->assertSame('English Label', $both->name);
        $this->assertSame('عربي فقط', $arOnly->name);
        $this->assertSame('English Only', $enOnly->name);
        $this->assertSame('', $neither->name);

        App::setLocale('ar');
        $this->assertSame('الاسم العربي', $both->name);
        $this->assertSame('عربي فقط', $arOnly->name);
        $this->assertSame('English Only', $enOnly->name);
        $this->assertSame('', $neither->name);
    }
}
