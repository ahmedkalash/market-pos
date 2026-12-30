<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tenant-scoped English localized columns (all VARCHAR(255), no defaults or indexes)
     * that become nullable so V1 Arabic-only records can leave English fields NULL.
     *
     * @var array<string, list<string>>
     */
    private const array ENGLISH_COLUMNS = [
        'companies' => ['name_en'],
        'stores' => ['name_en'],
        'product_categories' => ['name_en'],
        'products' => ['name_en'],
        'product_variants' => ['name_en'],
        'brands' => ['name_en'],
        'attributes' => ['name_en'],
        'units_of_measure' => ['name_en', 'abbreviation_en'],
        'tax_classes' => ['name_en'],
        'attribute_values' => ['value_en'],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (self::ENGLISH_COLUMNS as $tableName => $columns) {
            Schema::table($tableName, static function (Blueprint $table) use ($columns): void {
                foreach ($columns as $column) {
                    $table->string($column)->nullable()->change();
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (self::ENGLISH_COLUMNS as $tableName => $columns) {
            $nonNullColumns = array_values(array_filter(
                $columns,
                static fn (string $column): bool => DB::table($tableName)->whereNull($column)->doesntExist()
            ));

            if ($nonNullColumns === []) {
                continue;
            }

            Schema::table($tableName, static function (Blueprint $table) use ($nonNullColumns): void {
                foreach ($nonNullColumns as $column) {
                    $table->string($column)->nullable(false)->change();
                }
            });
        }
    }
};
