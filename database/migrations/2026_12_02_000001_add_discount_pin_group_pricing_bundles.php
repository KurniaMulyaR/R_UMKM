<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('discount_pin_hash')->nullable();
        });

        Schema::create('customer_groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('group_prices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('customer_group_id')->constrained('customer_groups')->cascadeOnDelete();
            $table->foreignUuid('product_variant_id')->constrained()->cascadeOnDelete();
            $table->uuid('unit_id')->nullable();
            $table->decimal('price', 18, 2);
            $table->timestamps();
            $table->index(['customer_group_id', 'product_variant_id']);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->uuid('customer_group_id')->nullable();
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->uuid('discount_approved_by_user_id')->nullable();
            $table->string('price_group_name', 80)->nullable();
        });

        Schema::table('promotions', function (Blueprint $table) {
            $table->json('bundle_items')->nullable();
            $table->decimal('bundle_price', 18, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('promotions', function (Blueprint $table) {
            $table->dropColumn(['bundle_items', 'bundle_price']);
        });
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn(['discount_approved_by_user_id', 'price_group_name']);
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('customer_group_id');
        });
        Schema::dropIfExists('group_prices');
        Schema::dropIfExists('customer_groups');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('discount_pin_hash');
        });
    }
};
