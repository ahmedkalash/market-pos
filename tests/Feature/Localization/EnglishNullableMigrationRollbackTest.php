<?php

namespace Tests\Feature\Localization;

use App\Models\Company;
use App\Models\Product;
use App\Models\Store;
use App\Models\UnitOfMeasure;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EnglishNullableMigrationRollbackTest extends TestCase
{
    use DatabaseTruncation;

    public function test_down_skips_columns_with_null_values_reverts_non_null_columns_and_up_restores_nullable(): void
    {
        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_30_042536_make_english_localized_columns_nullable.php');

        $company = Company::factory()->create([
            'name_ar' => 'شركة اختبار',
            'name_en' => 'Test Company',
        ]);

        $store = Store::factory()->create([
            'company_id' => $company->id,
            'name_ar' => 'فرع اختبار',
            'name_en' => 'Test Store',
        ]);

        // Table with NULL in name_en -> down() must skip products.name_en cleanly without SQL 1265 truncation
        Product::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'name_ar' => 'منتج عربي فقط',
            'name_en' => null,
        ]);

        // Table with TWO columns: non-NULL name_en AND NULL abbreviation_en
        // -> down() must revert name_en to NOT NULL while keeping abbreviation_en nullable
        UnitOfMeasure::factory()->create([
            'company_id' => $company->id,
            'store_id' => $store->id,
            'name_ar' => 'كرتونة',
            'name_en' => 'Carton',
            'abbreviation_ar' => 'كرتونة',
            'abbreviation_en' => null,
        ]);

        try {
            $migration->down();

            // products.name_en contained NULL -> remained nullable (YES)
            $this->assertSame('YES', $this->columnNullable('products', 'name_en'));

            // units_of_measure.name_en had no NULLs -> reverted to NOT NULL (NO)
            // units_of_measure.abbreviation_en contained NULL -> remained nullable (YES)
            $this->assertSame('NO', $this->columnNullable('units_of_measure', 'name_en'));
            $this->assertSame('YES', $this->columnNullable('units_of_measure', 'abbreviation_en'));

            // stores.name_en had no NULLs -> reverted to NOT NULL (NO)
            $this->assertSame('NO', $this->columnNullable('stores', 'name_en'));
        } finally {
            // Always restore the schema to the migrated state and wipe committed rows
            // so subsequent RefreshDatabase tests on the same worker see a clean database.
            $migration->up();
            $this->truncateTablesForAllConnections();
        }

        // Verify up() idempotently restored all 11 English columns to nullable (YES)
        $expectedNullable = [
            ['companies', 'name_en'],
            ['stores', 'name_en'],
            ['product_categories', 'name_en'],
            ['products', 'name_en'],
            ['product_variants', 'name_en'],
            ['brands', 'name_en'],
            ['attributes', 'name_en'],
            ['units_of_measure', 'name_en'],
            ['units_of_measure', 'abbreviation_en'],
            ['tax_classes', 'name_en'],
            ['attribute_values', 'value_en'],
        ];

        foreach ($expectedNullable as [$table, $column]) {
            $this->assertSame(
                'YES',
                $this->columnNullable($table, $column),
                "Expected {$table}.{$column} to be nullable after migration up()",
            );
        }
    }

    private function columnNullable(string $table, string $column): string
    {
        $row = DB::selectOne(
            'SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [DB::getDatabaseName(), $table, $column],
        );

        $this->assertNotNull($row, "Column {$table}.{$column} not found");

        return (string) $row->IS_NULLABLE;
    }
}
