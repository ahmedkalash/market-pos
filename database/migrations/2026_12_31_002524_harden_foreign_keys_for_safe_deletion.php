<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Foreign keys upgraded from CASCADE or SET NULL to RESTRICT.
     *
     * @var list<array{table: string, column: string, references: string, previous: 'cascade'|'set null'}>
     */
    private array $foreignKeys = [
        // Store boundary & operational records
        ['table' => 'users', 'column' => 'store_id', 'references' => 'stores', 'previous' => 'set null'],
        ['table' => 'products', 'column' => 'store_id', 'references' => 'stores', 'previous' => 'cascade'],
        ['table' => 'product_variants', 'column' => 'store_id', 'references' => 'stores', 'previous' => 'cascade'],
        ['table' => 'product_barcodes', 'column' => 'store_id', 'references' => 'stores', 'previous' => 'cascade'],
        ['table' => 'sale_invoices', 'column' => 'store_id', 'references' => 'stores', 'previous' => 'cascade'],
        ['table' => 'sale_return_invoices', 'column' => 'store_id', 'references' => 'stores', 'previous' => 'cascade'],
        ['table' => 'purchase_invoices', 'column' => 'store_id', 'references' => 'stores', 'previous' => 'cascade'],
        ['table' => 'purchase_returns', 'column' => 'store_id', 'references' => 'stores', 'previous' => 'cascade'],
        ['table' => 'cash_shifts', 'column' => 'store_id', 'references' => 'stores', 'previous' => 'cascade'],
        ['table' => 'cash_movements', 'column' => 'store_id', 'references' => 'stores', 'previous' => 'cascade'],
        ['table' => 'inventory_movements', 'column' => 'store_id', 'references' => 'stores', 'previous' => 'cascade'],

        // Stock movement ledger
        ['table' => 'inventory_movements', 'column' => 'variant_id', 'references' => 'product_variants', 'previous' => 'cascade'],

        // Customers & Vendors financial history
        ['table' => 'sale_invoices', 'column' => 'customer_id', 'references' => 'customers', 'previous' => 'set null'],
        ['table' => 'sale_return_invoices', 'column' => 'customer_id', 'references' => 'customers', 'previous' => 'set null'],
        ['table' => 'purchase_invoices', 'column' => 'vendor_id', 'references' => 'vendors', 'previous' => 'set null'],
        ['table' => 'purchase_returns', 'column' => 'vendor_id', 'references' => 'vendors', 'previous' => 'set null'],

        // Staff audit attribution
        ['table' => 'sale_invoices', 'column' => 'created_by', 'references' => 'users', 'previous' => 'set null'],
        ['table' => 'sale_invoices', 'column' => 'finalized_by', 'references' => 'users', 'previous' => 'set null'],
        ['table' => 'sale_return_invoices', 'column' => 'created_by', 'references' => 'users', 'previous' => 'set null'],
        ['table' => 'sale_return_invoices', 'column' => 'finalized_by', 'references' => 'users', 'previous' => 'set null'],
        ['table' => 'purchase_invoices', 'column' => 'created_by', 'references' => 'users', 'previous' => 'set null'],
        ['table' => 'purchase_invoices', 'column' => 'finalized_by', 'references' => 'users', 'previous' => 'set null'],
        ['table' => 'purchase_returns', 'column' => 'created_by', 'references' => 'users', 'previous' => 'set null'],
        ['table' => 'purchase_returns', 'column' => 'finalized_by', 'references' => 'users', 'previous' => 'set null'],
        ['table' => 'inventory_movements', 'column' => 'user_id', 'references' => 'users', 'previous' => 'set null'],
        ['table' => 'cash_shifts', 'column' => 'closed_by', 'references' => 'users', 'previous' => 'set null'],
    ];

    public function up(): void
    {
        foreach ($this->foreignKeys as $fk) {
            Schema::table($fk['table'], function (Blueprint $table) use ($fk): void {
                $table->dropForeign([$fk['column']]);
                $table->foreign($fk['column'])
                    ->references('id')
                    ->on($fk['references'])
                    ->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->foreignKeys) as $fk) {
            Schema::table($fk['table'], function (Blueprint $table) use ($fk): void {
                $table->dropForeign([$fk['column']]);
                $foreign = $table->foreign($fk['column'])
                    ->references('id')
                    ->on($fk['references']);

                if ($fk['previous'] === 'cascade') {
                    $foreign->cascadeOnDelete();
                } else {
                    $foreign->nullOnDelete();
                }
            });
        }
    }
};
