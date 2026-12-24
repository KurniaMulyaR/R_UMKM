<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->string('line_type', 8)->default('stock');
            $table->string('asset_category', 64)->nullable();
            $table->unsignedSmallInteger('asset_useful_life_months')->nullable();
        });
        Schema::create('asset_fiscal_groups', function (Blueprint $table) {
            $table->string('code', 16)->primary();
            $table->string('name', 80);
            $table->unsignedSmallInteger('life_years');
            $table->decimal('straight_line_rate', 6, 3);
            $table->decimal('declining_balance_rate', 6, 3)->nullable();
            $table->boolean('is_building')->default(false);
            $table->string('examples', 300)->nullable();
            $table->timestamps();
        });
        $now = now();
        foreach ([
            ['group1', 'Kelompok 1 (4 tahun)', 4, 25, 50, false, 'Laptop dan komputer, printer, mesin kasir, meja dan kursi kayu, peralatan dapur, sepeda motor'],
            ['group2', 'Kelompok 2 (8 tahun)', 8, 12.5, 25, false, 'Freezer dan kulkas display, mesin kopi, mebel logam, mobil dan mobil box'],
            ['group3', 'Kelompok 3 (16 tahun)', 16, 6.25, 12.5, false, 'Mesin produksi, truk berat'],
            ['group4', 'Kelompok 4 (20 tahun)', 20, 5, 10, false, 'Alat berat, mesin industri berat'],
            ['building', 'Bangunan permanen (20 tahun)', 20, 5, null, true, 'Ruko, gudang, kios permanen'],
        ] as [$code, $name, $years, $sl, $db, $building, $examples]) {
            DB::table('asset_fiscal_groups')->insert(['code' => $code, 'name' => $name, 'life_years' => $years, 'straight_line_rate' => $sl, 'declining_balance_rate' => $db, 'is_building' => $building, 'examples' => $examples, 'created_at' => $now, 'updated_at' => $now]);
        }
        Schema::table('business_assets', function (Blueprint $table) {
            $table->string('fiscal_group', 16)->nullable();
            $table->string('depreciation_method', 20)->default('straight_line');
        });
    }

    public function down(): void
    {
        Schema::table('business_assets', function (Blueprint $table) {
            $table->dropColumn(['fiscal_group', 'depreciation_method']);
        });
        Schema::dropIfExists('asset_fiscal_groups');
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->dropColumn(['line_type', 'asset_category', 'asset_useful_life_months']);
        });
    }
};
