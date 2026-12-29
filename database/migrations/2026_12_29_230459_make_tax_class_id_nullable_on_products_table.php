<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['tax_class_id']);
            $table->unsignedBigInteger('tax_class_id')->nullable()->change();
            $table->foreign('tax_class_id')
                ->references('id')
                ->on('tax_classes')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['tax_class_id']);
            $table->unsignedBigInteger('tax_class_id')->nullable(false)->change();
            $table->foreign('tax_class_id')
                ->references('id')
                ->on('tax_classes')
                ->restrictOnDelete();
        });
    }
};
