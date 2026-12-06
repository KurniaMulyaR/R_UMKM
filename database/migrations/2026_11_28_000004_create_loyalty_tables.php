<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('loyalty_ledger')) {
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
        }

        if (! Schema::hasTable('loyalty_vouchers')) {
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
        }

        if (! Schema::hasTable('loyalty_voucher_redemptions')) {
            Schema::create('loyalty_voucher_redemptions', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('tenant_id');
                $table->uuid('voucher_id');
                $table->uuid('sale_id');
                $table->uuid('customer_id')->nullable();
                $table->decimal('amount', 18, 2);
                $table->timestamp('reversed_at')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        // Ensure missing constraints and indexes exist when resuming after MySQL's
        // non-transactional DDL left this table partially created.
        if (! Schema::hasForeignKey('loyalty_voucher_redemptions', ['tenant_id'])) {
            Schema::table('loyalty_voucher_redemptions', function (Blueprint $table) {
                $table->foreign('tenant_id', 'lvr_tenant_fk')->references('id')->on('tenants')->cascadeOnDelete();
            });
        }
        if (! Schema::hasForeignKey('loyalty_voucher_redemptions', ['voucher_id'])) {
            Schema::table('loyalty_voucher_redemptions', function (Blueprint $table) {
                $table->foreign('voucher_id', 'lvr_voucher_fk')->references('id')->on('loyalty_vouchers')->cascadeOnDelete();
            });
        }
        if (! Schema::hasIndex('loyalty_voucher_redemptions', ['tenant_id', 'voucher_id', 'customer_id'])) {
            Schema::table('loyalty_voucher_redemptions', function (Blueprint $table) {
                $table->index(['tenant_id', 'voucher_id', 'customer_id'], 'lvr_tenant_voucher_customer_idx');
            });
        }
        if (! Schema::hasIndex('loyalty_voucher_redemptions', ['sale_id'])) {
            Schema::table('loyalty_voucher_redemptions', function (Blueprint $table) {
                $table->index('sale_id', 'lvr_sale_idx');
            });
        }

        Schema::table('customers', function (Blueprint $table) {
            if (! Schema::hasColumn('customers', 'loyalty_points')) {
                $table->integer('loyalty_points')->default(0);
            }
            if (! Schema::hasColumn('customers', 'loyalty_spend')) {
                $table->decimal('loyalty_spend', 18, 2)->default(0);
            }
        });

        Schema::table('sales', function (Blueprint $table) {
            if (! Schema::hasColumn('sales', 'loyalty_points_earned')) {
                $table->unsignedInteger('loyalty_points_earned')->default(0);
            }
            if (! Schema::hasColumn('sales', 'loyalty_points_reversed')) {
                $table->unsignedInteger('loyalty_points_reversed')->default(0);
            }
            if (! Schema::hasColumn('sales', 'loyalty_points_redeemed')) {
                $table->unsignedInteger('loyalty_points_redeemed')->default(0);
            }
            if (! Schema::hasColumn('sales', 'loyalty_redeem_amount')) {
                $table->decimal('loyalty_redeem_amount', 18, 2)->default(0);
            }
            if (! Schema::hasColumn('sales', 'voucher_amount')) {
                $table->decimal('voucher_amount', 18, 2)->default(0);
            }
            if (! Schema::hasColumn('sales', 'voucher_code')) {
                $table->string('voucher_code', 40)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $columns = ['loyalty_points_earned', 'loyalty_points_reversed', 'loyalty_points_redeemed', 'loyalty_redeem_amount', 'voucher_amount', 'voucher_code'];
            $existing = array_values(array_filter($columns, fn (string $column): bool => Schema::hasColumn('sales', $column)));

            if ($existing !== []) {
                $table->dropColumn($existing);
            }
        });

        Schema::table('customers', function (Blueprint $table) {
            $columns = ['loyalty_points', 'loyalty_spend'];
            $existing = array_values(array_filter($columns, fn (string $column): bool => Schema::hasColumn('customers', $column)));

            if ($existing !== []) {
                $table->dropColumn($existing);
            }
        });

        Schema::dropIfExists('loyalty_voucher_redemptions');
        Schema::dropIfExists('loyalty_vouchers');
        Schema::dropIfExists('loyalty_ledger');
    }
};
