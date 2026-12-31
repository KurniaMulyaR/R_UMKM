<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_quota_grants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('period', 7);
            $table->unsignedInteger('extra');
            $table->string('reason', 300);
            $table->foreignUuid('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'period']);
        });

        Schema::create('platform_audit_chain', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id')->nullable();
            $table->uuid('actor_user_id')->nullable();
            $table->string('action', 64);
            $table->text('detail')->nullable();
            $table->string('prev_hash', 64);
            $table->string('hash', 64);
            $table->timestamp('occurred_at');
            $table->index(['tenant_id', 'occurred_at']);
        });

        Schema::create('platform_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 24);
            $table->string('severity', 8)->default('warning');
            $table->uuid('tenant_id')->nullable();
            $table->string('message', 255);
            $table->string('dedupe_key', 120)->unique();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['resolved_at', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_alerts');
        Schema::dropIfExists('platform_audit_chain');
        Schema::dropIfExists('ai_quota_grants');
    }
};
