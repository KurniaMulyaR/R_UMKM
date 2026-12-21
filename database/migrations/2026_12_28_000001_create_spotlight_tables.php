<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('spotlight_consents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('version', 12);
            $table->boolean('allow_name')->default(true);
            $table->boolean('allow_story')->default(false);
            $table->boolean('allow_growth')->default(false);
            $table->text('story')->nullable();
            $table->timestamp('granted_at');
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
            $table->unique('tenant_id');
        });

        Schema::create('spotlight_assessments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('period', 7);
            $table->string('niche', 12);
            $table->string('size_class', 10)->nullable();
            $table->string('status', 12);
            $table->decimal('score', 6, 2)->default(0);
            $table->decimal('growth_percent', 8, 2)->nullable();
            $table->decimal('net_revenue', 16, 2)->default(0);
            $table->unsignedInteger('sales_count')->default(0);
            $table->unsignedInteger('repeat_customers')->default(0);
            $table->decimal('consistency', 5, 4)->default(0);
            $table->decimal('tidiness', 5, 4)->default(0);
            $table->json('flags')->nullable();
            $table->string('reason', 200)->nullable();
            $table->unsignedInteger('rank_in_group')->nullable();
            $table->text('review_note')->nullable();
            $table->foreignUuid('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['period', 'tenant_id']);
            $table->index(['period', 'niche', 'size_class', 'status']);
        });

        Schema::create('spotlight_campaigns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title', 120);
            $table->string('theme', 120);
            $table->string('period', 7);
            $table->string('channel', 160)->nullable();
            $table->string('status', 10)->default('draft');
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });

        Schema::create('spotlight_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('campaign_id')->constrained('spotlight_campaigns')->cascadeOnDelete();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('assessment_id')->nullable()->constrained('spotlight_assessments')->nullOnDelete();
            $table->string('status', 14)->default('invited');
            $table->text('caption');
            $table->boolean('shows_growth')->default(false);
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();
            $table->unique(['campaign_id', 'tenant_id']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('spotlight_objections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('assessment_id')->constrained('spotlight_assessments')->cascadeOnDelete();
            $table->text('message');
            $table->string('status', 10)->default('open');
            $table->text('response')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['spotlight_objections', 'spotlight_entries', 'spotlight_campaigns', 'spotlight_assessments', 'spotlight_consents'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
