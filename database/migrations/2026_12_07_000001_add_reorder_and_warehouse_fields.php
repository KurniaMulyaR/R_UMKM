<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('max_stock', 18, 4)->nullable()->after('min_stock');
            $table->foreignUuid('preferred_supplier_id')->nullable()->after('max_stock')->constrained('suppliers')->nullOnDelete();
        });

        Schema::table('outlets', function (Blueprint $table) {
            $table->string('location_type', 16)->default('outlet')->after('code');
        });
    }

    public function down(): void
    {
        Schema::table('outlets', function (Blueprint $table) {
            $table->dropColumn('location_type');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('preferred_supplier_id');
            $table->dropColumn('max_stock');
        });
    }
};
