<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_invoices', function (Blueprint $table) {
            $table->foreignId('cash_shift_id')
                ->nullable()
                ->after('store_id')
                ->constrained('cash_shifts')
                ->nullOnDelete();

            $table->index(['cash_shift_id', 'status', 'payment_method'], 'sale_invoices_shift_status_payment_idx');
        });
    }

    public function down(): void
    {
        Schema::table('sale_invoices', function (Blueprint $table) {
            $table->dropIndex('sale_invoices_shift_status_payment_idx');
            $table->dropConstrainedForeignId('cash_shift_id');
        });
    }
};
