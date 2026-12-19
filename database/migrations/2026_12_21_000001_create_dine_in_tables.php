<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dining_areas', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('dining_tables', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('dining_area_id')->constrained('dining_areas')->cascadeOnDelete();
            $table->string('name', 40);
            $table->unsignedSmallInteger('seats')->default(4);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['outlet_id', 'name']);
        });

        Schema::create('kitchen_stations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('product_categories', function (Blueprint $table) {
            $table->foreignUuid('kitchen_station_id')->nullable()->constrained('kitchen_stations')->nullOnDelete();
        });

        Schema::create('modifier_groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->unsignedSmallInteger('min_select')->default(0);
            $table->unsignedSmallInteger('max_select')->default(1);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('modifiers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('modifier_group_id')->constrained('modifier_groups')->cascadeOnDelete();
            $table->string('name', 80);
            $table->decimal('price_delta', 18, 2)->default(0);
            $table->foreignUuid('ingredient_variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->decimal('ingredient_quantity', 18, 4)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('product_modifier_groups', function (Blueprint $table) {
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignUuid('modifier_group_id')->constrained('modifier_groups')->cascadeOnDelete();
            $table->primary(['product_id', 'modifier_group_id']);
        });

        Schema::create('dine_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('dining_table_id')->nullable()->constrained('dining_tables')->nullOnDelete();
            $table->string('order_number', 40);
            $table->string('status', 12)->default('open');
            $table->unsignedSmallInteger('guests')->default(1);
            $table->string('note', 255)->nullable();
            $table->timestamp('bill_requested_at')->nullable();
            $table->foreignUuid('opened_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'order_number']);
            $table->index(['tenant_id', 'outlet_id', 'status']);
        });

        Schema::create('kitchen_tickets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('dine_order_id')->constrained('dine_orders')->cascadeOnDelete();
            $table->foreignUuid('kitchen_station_id')->nullable()->constrained('kitchen_stations')->nullOnDelete();
            $table->string('ticket_number', 20);
            $table->string('table_label', 80)->nullable();
            $table->string('status', 12)->default('new');
            $table->timestamp('sent_at');
            $table->timestamp('ready_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'outlet_id', 'status']);
        });

        Schema::create('dine_order_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('dine_order_id')->constrained('dine_orders')->cascadeOnDelete();
            $table->foreignUuid('product_variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->foreignUuid('product_id')->constrained('products')->restrictOnDelete();
            $table->string('name', 160);
            $table->decimal('quantity', 12, 2);
            $table->decimal('unit_price', 18, 2);
            $table->json('modifiers')->nullable();
            $table->json('extra_usage')->nullable();
            $table->string('note', 255)->nullable();
            $table->foreignUuid('kitchen_station_id')->nullable()->constrained('kitchen_stations')->nullOnDelete();
            $table->foreignUuid('kitchen_ticket_id')->nullable()->constrained('kitchen_tickets')->nullOnDelete();
            $table->string('status', 12)->default('draft');
            $table->string('bill_label', 40)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->foreignUuid('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('sale_id')->nullable()->constrained('sales')->nullOnDelete();
            $table->timestamps();
            $table->index(['dine_order_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dine_order_items');
        Schema::dropIfExists('kitchen_tickets');
        Schema::dropIfExists('dine_orders');
        Schema::dropIfExists('product_modifier_groups');
        Schema::dropIfExists('modifiers');
        Schema::dropIfExists('modifier_groups');
        Schema::table('product_categories', function (Blueprint $table) {
            $table->dropConstrainedForeignId('kitchen_station_id');
        });
        Schema::dropIfExists('kitchen_stations');
        Schema::dropIfExists('dining_tables');
        Schema::dropIfExists('dining_areas');
    }
};
