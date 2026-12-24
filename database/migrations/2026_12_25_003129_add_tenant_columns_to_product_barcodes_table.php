<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('product_barcodes', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->after('id');
            $table->unsignedBigInteger('store_id')->nullable()->after('company_id');
        });

        DB::statement('
            UPDATE product_barcodes
            INNER JOIN product_variants ON product_variants.id = product_barcodes.product_variant_id
            SET product_barcodes.company_id = product_variants.company_id,
                product_barcodes.store_id = product_variants.store_id
        ');

        Schema::table('product_barcodes', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable(false)->change();
            $table->unsignedBigInteger('store_id')->nullable(false)->change();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('store_id')->references('id')->on('stores')->cascadeOnDelete();

            $table->dropUnique(['barcode']);
            $table->unique(['company_id', 'store_id', 'barcode'], 'product_barcodes_company_store_barcode_unique');
            $table->index(['store_id', 'barcode'], 'product_barcodes_store_barcode_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('product_barcodes', function (Blueprint $table) {
            $table->dropUnique('product_barcodes_company_store_barcode_unique');
            $table->dropIndex('product_barcodes_store_barcode_index');
            $table->dropForeign(['company_id']);
            $table->dropForeign(['store_id']);
            $table->dropColumn(['company_id', 'store_id']);
            $table->unique('barcode');
        });
    }
};
