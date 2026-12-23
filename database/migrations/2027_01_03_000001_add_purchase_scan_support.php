<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->string('supplier_invoice_number', 80)->nullable();
            $table->date('supplier_invoice_date')->nullable();
            $table->string('source', 16)->default('manual');
            $table->index(['tenant_id', 'supplier_id', 'supplier_invoice_number'], 'purchase_orders_invoice_idx');
        });
        Schema::create('purchase_item_aliases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->foreignUuid('product_variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->string('alias', 200);
            $table->timestamps();
            $table->unique(['tenant_id', 'supplier_id', 'alias']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_item_aliases');
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropIndex('purchase_orders_invoice_idx');
            $table->dropColumn(['supplier_invoice_number', 'supplier_invoice_date', 'source']);
        });
    }
};
