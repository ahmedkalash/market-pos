<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_return_invoices', function (Blueprint $table): void {
            $table->string('refund_method', 30)->nullable()->index()->after('status');
            $table->foreignId('cash_shift_id')
                ->nullable()
                ->after('store_id')
                ->constrained('cash_shifts')
                ->nullOnDelete();
            $table->string('refund_cash_source', 20)->nullable()->after('refund_method');

            $table->index(
                ['cash_shift_id', 'status', 'refund_method', 'refund_cash_source'],
                'sale_return_invoices_shift_refund_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('sale_return_invoices', function (Blueprint $table): void {
            $table->dropIndex('sale_return_invoices_shift_refund_idx');
            $table->dropConstrainedForeignId('cash_shift_id');
            $table->dropColumn(['refund_cash_source', 'refund_method']);
        });
    }
};
