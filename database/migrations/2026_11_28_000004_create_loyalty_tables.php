<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_ledger', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->uuid('sale_id')->nullable();
            $table->string('type', 16);
            $table->integer('points');
            $table->unsignedInteger('remaining')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->string('note', 255)->nullable();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['tenant_id', 'customer_id', 'created_at']);
            $table->index(['tenant_id', 'sale_id']);
            $table->index(['type', 'remaining', 'expires_at']);
        });

        Schema::create('loyalty_vouchers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('name', 160);
            $table->string('discount_kind', 16);
            $table->decimal('discount_value', 18, 2);
            $table->decimal('min_purchase', 18, 2)->default(0);
            $table->decimal('max_discount', 18, 2)->nullable();
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('used_count')->default(0);
            $table->boolean('once_per_customer')->default(false);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('loyalty_voucher_redemptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('voucher_id')->constrained('loyalty_vouchers')->cascadeOnDelete();
            $table->uuid('sale_id');
            $table->uuid('customer_id')->nullable();
            $table->decimal('amount', 18, 2);
            $table->timestamp('reversed_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['tenant_id', 'voucher_id', 'customer_id']);
            $table->index('sale_id');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->integer('loyalty_points')->default(0);
            $table->decimal('loyalty_spend', 18, 2)->default(0);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->unsignedInteger('loyalty_points_earned')->default(0);
            $table->unsignedInteger('loyalty_points_reversed')->default(0);
            $table->unsignedInteger('loyalty_points_redeemed')->default(0);
            $table->decimal('loyalty_redeem_amount', 18, 2)->default(0);
            $table->decimal('voucher_amount', 18, 2)->default(0);
            $table->string('voucher_code', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn(['loyalty_points_earned', 'loyalty_points_reversed', 'loyalty_points_redeemed', 'loyalty_redeem_amount', 'voucher_amount', 'voucher_code']);
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['loyalty_points', 'loyalty_spend']);
        });
        Schema::dropIfExists('loyalty_voucher_redemptions');
        Schema::dropIfExists('loyalty_vouchers');
        Schema::dropIfExists('loyalty_ledger');
    }
};
