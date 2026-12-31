<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->unsignedBigInteger('company_id')->nullable()->after('id');
        });

        // Backfill company_id from the owning store for all existing ledger rows.
        DB::table('inventory_movements')
            ->join('stores', 'stores.id', '=', 'inventory_movements.store_id')
            ->whereNull('inventory_movements.company_id')
            ->update([
                'inventory_movements.company_id' => DB::raw('stores.company_id'),
            ]);

        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->unsignedBigInteger('company_id')->nullable(false)->change();
            $table->foreign('company_id')
                ->references('id')
                ->on('companies')
                ->cascadeOnDelete();
            $table->index(['company_id', 'created_at'], 'inventory_movements_company_created_idx');
            $table->index(['company_id', 'store_id', 'created_at'], 'inventory_movements_company_store_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->dropIndex('inventory_movements_company_store_created_idx');
            $table->dropIndex('inventory_movements_company_created_idx');
            $table->dropForeign(['company_id']);
            $table->dropColumn('company_id');
        });
    }
};
