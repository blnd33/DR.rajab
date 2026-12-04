<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The supplier's own order inside a category (the row in the doctor's workbook), so lists
 * keep heads with heads, stems with stems, cups with cups. Existing products were imported
 * in workbook order, so their id is their position until the next import sets it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function ($table) {
            $table->unsignedInteger('catalog_position')->nullable()->after('category_id');
            $table->index(['category_id', 'catalog_position']);
        });

        DB::table('products')->update(['catalog_position' => DB::raw('id')]);
    }

    public function down(): void
    {
        Schema::table('products', function ($table) {
            $table->dropIndex(['category_id', 'catalog_position']);
            $table->dropColumn('catalog_position');
        });
    }
};
