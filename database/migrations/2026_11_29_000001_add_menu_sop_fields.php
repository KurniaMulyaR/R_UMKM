<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('show_in_product_stock')->default(true);
        });

        Schema::table('recipes', function (Blueprint $table) {
            $table->longText('preparation_steps')->nullable();
        });

    }

    public function down(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->dropColumn('preparation_steps');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('show_in_product_stock');
        });
    }
};
