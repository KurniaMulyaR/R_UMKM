<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('platform_role', 16)->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
        });

        Schema::create('tenant_feature_flags', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('feature', 24);
            $table->boolean('enabled')->default(false);
            $table->string('reason', 300)->nullable();
            $table->foreignUuid('set_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'feature']);
        });

        Schema::create('tenant_notices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->text('body');
            $table->timestamp('expires_at')->nullable();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'expires_at']);
        });

        Schema::create('security_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->nullable();
            $table->string('identity', 120)->nullable();
            $table->string('event', 24);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 200)->nullable();
            $table->timestamp('occurred_at');
            $table->index(['event', 'occurred_at']);
            $table->index(['identity', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_events');
        Schema::dropIfExists('tenant_notices');
        Schema::dropIfExists('tenant_feature_flags');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['platform_role', 'two_factor_confirmed_at', 'two_factor_recovery_codes']);
        });
    }
};
