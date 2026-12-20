<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->renameColumn('require_open_shift', 'pos_require_open_shift');
        });

        Schema::table('stores', function (Blueprint $table): void {
            $table->boolean('back_office_require_open_shift')
                ->default(false)
                ->after('pos_require_open_shift');
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->dropColumn('back_office_require_open_shift');
        });

        Schema::table('stores', function (Blueprint $table): void {
            $table->renameColumn('pos_require_open_shift', 'require_open_shift');
        });
    }
};
