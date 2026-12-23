<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignUuid('primary_supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->decimal('purchase_pack_size', 18, 4)->default(1);
        });
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->timestamp('whatsapp_opened_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropColumn('whatsapp_opened_at');
        });
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('primary_supplier_id');
            $table->dropColumn('purchase_pack_size');
        });
    }
};
