<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('community_posts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('author_name', 80);
            $table->string('business_name', 120)->nullable();
            $table->string('category', 24);
            $table->string('kind', 12)->default('question');
            $table->string('title', 160);
            $table->text('body');
            $table->string('status', 10)->default('open');
            $table->uuid('best_reply_id')->nullable();
            $table->unsignedInteger('reply_count')->default(0);
            $table->unsignedInteger('vote_count')->default(0);
            $table->string('feature_status', 12)->nullable();
            $table->boolean('is_pinned')->default(false);
            $table->boolean('has_disclaimer')->default(false);
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'category', 'last_activity_at']);
            $table->index(['kind', 'vote_count']);
        });

        Schema::create('community_replies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('post_id')->constrained('community_posts')->cascadeOnDelete();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('author_name', 80);
            $table->string('business_name', 120)->nullable();
            $table->text('body');
            $table->string('status', 10)->default('visible');
            $table->boolean('is_official')->default(false);
            $table->boolean('has_disclaimer')->default(false);
            $table->unsignedInteger('helpful_count')->default(0);
            $table->timestamps();
            $table->index(['post_id', 'created_at']);
        });

        Schema::create('community_helpful', function (Blueprint $table) {
            $table->uuid('reply_id');
            $table->uuid('user_id');
            $table->timestamp('created_at')->nullable();
            $table->primary(['reply_id', 'user_id']);
        });

        Schema::create('community_post_votes', function (Blueprint $table) {
            $table->uuid('post_id');
            $table->uuid('user_id');
            $table->timestamp('created_at')->nullable();
            $table->primary(['post_id', 'user_id']);
        });

        Schema::create('community_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('subject_type', 8);
            $table->uuid('subject_id');
            $table->uuid('reporter_user_id');
            $table->string('reason', 300);
            $table->string('status', 10)->default('open');
            $table->uuid('handled_by_user_id')->nullable();
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
            $table->unique(['subject_type', 'subject_id', 'reporter_user_id'], 'community_report_once');
            $table->index(['status', 'created_at']);
        });

        Schema::create('community_announcements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 12);
            $table->string('title', 160);
            $table->text('body');
            $table->string('state', 14)->nullable();
            $table->boolean('is_published')->default(true);
            $table->timestamp('published_at')->nullable();
            $table->uuid('created_by_user_id')->nullable();
            $table->timestamps();
            $table->index(['is_published', 'kind', 'published_at']);
        });
    }

    public function down(): void
    {
        foreach (['community_announcements', 'community_reports', 'community_post_votes', 'community_helpful', 'community_replies', 'community_posts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
