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
        Schema::table('units_of_measure', function (Blueprint $table) {
            $table->boolean('allow_decimals')->default(false)->after('abbreviation_ar');
            $table->unsignedTinyInteger('allowed_decimals')->default(0)->after('allow_decimals');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('units_of_measure', function (Blueprint $table) {
            $table->dropColumn(['allow_decimals', 'allowed_decimals']);
        });
    }
};
