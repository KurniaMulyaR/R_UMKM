<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_channels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('key', 24);
            $table->string('name', 80);
            $table->string('adapter', 24)->default('manual');
            $table->boolean('is_active')->default(true);
            $table->decimal('stock_buffer', 18, 4)->default(0);
            $table->decimal('price_markup_percent', 6, 2)->default(0);
            $table->decimal('commission_percent', 6, 2)->default(0);
            $table->decimal('service_fee_percent', 6, 2)->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'key']);
        });

        Schema::create('channel_listings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('channel_id')->constrained('sales_channels')->cascadeOnDelete();
            $table->foreignUuid('product_variant_id')->constrained()->cascadeOnDelete();
            $table->string('external_sku', 120);
            $table->string('external_item_id', 120)->nullable();
            $table->decimal('buffer_override', 18, 4)->nullable();
            $table->decimal('channel_price', 18, 2)->nullable();
            $table->decimal('last_pushed_qty', 18, 4)->nullable();
            $table->decimal('last_pushed_price', 18, 2)->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
            $table->unique(['channel_id', 'product_variant_id']);
            $table->unique(['channel_id', 'external_sku']);
        });

        Schema::create('channel_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('channel_id')->constrained('sales_channels')->cascadeOnDelete();
            $table->foreignUuid('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->string('external_order_id', 80);
            $table->string('buyer_name')->nullable();
            $table->text('shipping_address')->nullable();
            $table->string('tracking_number', 80)->nullable();
            $table->decimal('gross_amount', 18, 2)->default(0);
            $table->decimal('platform_fee', 18, 2)->default(0);
            $table->decimal('shipping_fee', 18, 2)->default(0);
            $table->decimal('settled_amount', 18, 2)->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();
            $table->unique(['channel_id', 'external_order_id']);
            $table->index(['tenant_id', 'channel_id', 'settled_at']);
        });

        Schema::create('channel_sync_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('channel_id')->constrained('sales_channels')->cascadeOnDelete();
            $table->string('kind', 24);
            $table->string('status', 12);
            $table->text('message');
            $table->json('context')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['tenant_id', 'channel_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_sync_logs');
        Schema::dropIfExists('channel_orders');
        Schema::dropIfExists('channel_listings');
        Schema::dropIfExists('sales_channels');
    }
};
