<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_posts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 120);
            $table->text('caption');
            $table->string('hashtags', 400)->nullable();
            $table->string('media_path')->nullable();
            $table->string('link_url', 400)->nullable();
            $table->string('tracking_code', 24);
            $table->string('voucher_code', 40)->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->string('status', 12)->default('draft');
            $table->timestamps();
            $table->unique(['tenant_id', 'tracking_code']);
            $table->index(['tenant_id', 'status', 'scheduled_at']);
        });

        Schema::create('social_post_targets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('post_id')->constrained('social_posts')->cascadeOnDelete();
            $table->string('platform', 12);
            $table->string('status', 12)->default('pending');
            $table->timestamp('published_at')->nullable();
            $table->string('external_url', 400)->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->unsignedInteger('reach')->default(0);
            $table->unsignedInteger('likes')->default(0);
            $table->unsignedInteger('comments')->default(0);
            $table->unsignedInteger('clicks')->default(0);
            $table->timestamps();
            $table->unique(['post_id', 'platform']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_post_targets');
        Schema::dropIfExists('social_posts');
    }
};
