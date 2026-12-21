<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_return_invoices', function (Blueprint $table): void {
            $table->index(
                ['company_id', 'refund_cash_source'],
                'sale_return_invoices_company_cash_source_idx'
            );
        });

        Schema::table('cash_shifts', function (Blueprint $table): void {
            $table->index(
                ['company_id', 'store_id', 'variance'],
                'cash_shifts_company_store_variance_idx'
            );
            $table->index(
                ['company_id', 'store_id', 'opened_at'],
                'cash_shifts_company_store_opened_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('cash_shifts', function (Blueprint $table): void {
            $table->dropIndex('cash_shifts_company_store_opened_idx');
            $table->dropIndex('cash_shifts_company_store_variance_idx');
        });

        Schema::table('sale_return_invoices', function (Blueprint $table): void {
            $table->dropIndex('sale_return_invoices_company_cash_source_idx');
        });
    }
};
