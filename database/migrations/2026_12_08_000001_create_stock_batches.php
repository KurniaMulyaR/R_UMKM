<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('track_batch')->default(false)->after('track_stock');
        });

        Schema::create('stock_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('product_variant_id')->constrained()->cascadeOnDelete();
            $table->string('batch_number', 64);
            $table->date('expires_on')->nullable();
            $table->decimal('quantity', 18, 4)->default(0);
            $table->decimal('received_quantity', 18, 4)->default(0);
            $table->decimal('unit_cost', 18, 2)->default(0);
            $table->string('source_type', 32)->nullable();
            $table->uuid('source_id')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'outlet_id', 'product_variant_id', 'batch_number'], 'stock_batches_unique_number');
            $table->index(['tenant_id', 'outlet_id', 'expires_on'], 'stock_batches_expiry_idx');
        });

        Schema::create('stock_batch_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('stock_batch_id')->constrained('stock_batches')->cascadeOnDelete();
            $table->uuid('stock_movement_id')->index();
            $table->uuid('origin_movement_id')->nullable()->index();
            $table->decimal('quantity_delta', 18, 4);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_batch_movements');
        Schema::dropIfExists('stock_batches');
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('track_batch');
        });
    }
};
