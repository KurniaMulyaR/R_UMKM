<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_portal_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('sale_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->text('token_encrypted');
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_viewed_at')->nullable();
            $table->unsignedInteger('view_count')->default(0);
            $table->timestamps();
            $table->index(['tenant_id', 'sale_id']);
        });

        Schema::create('api_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->char('token_hash', 64)->unique();
            $table->string('token_prefix', 12);
            $table->string('scope', 12)->default('read');
            $table->unsignedSmallInteger('rate_limit_per_minute')->default(60);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'revoked_at']);
        });

        Schema::table('payment_gateway_charges', function (Blueprint $table) {
            $table->uuid('portal_link_id')->nullable()->after('sale_id');
            $table->uuid('applied_payment_id')->nullable()->after('portal_link_id');
            $table->index(['tenant_id', 'portal_link_id']);
        });
    }

    public function down(): void
    {
        Schema::table('payment_gateway_charges', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'portal_link_id']);
            $table->dropColumn(['portal_link_id', 'applied_payment_id']);
        });
        Schema::dropIfExists('api_tokens');
        Schema::dropIfExists('customer_portal_links');
    }
};
