<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('type', 16);
            $table->string('scope_type', 16)->default('all');
            $table->uuid('scope_id')->nullable();
            $table->string('discount_kind', 16)->nullable();
            $table->decimal('discount_value', 18, 2)->nullable();
            $table->unsignedInteger('buy_quantity')->nullable();
            $table->unsignedInteger('free_quantity')->nullable();
            $table->json('tiers')->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->boolean('is_stackable')->default(false);
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->decimal('promo_total', 18, 2)->default(0);
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->decimal('promo_discount', 18, 2)->default(0);
            $table->uuid('promo_id')->nullable();
            $table->string('promo_name', 160)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropColumn(['promo_discount', 'promo_id', 'promo_name']);
        });
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn('promo_total');
        });
        Schema::dropIfExists('promotions');
    }
};
