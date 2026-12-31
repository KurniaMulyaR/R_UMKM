<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('community_images', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('post_id')->constrained('community_posts')->cascadeOnDelete();
            $table->uuid('tenant_id');
            $table->string('path', 200);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('community_moderators', function (Blueprint $table) {
            $table->uuid('user_id')->primary();
            $table->uuid('granted_by_user_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('community_notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('type', 16);
            $table->uuid('post_id')->nullable();
            $table->string('text', 200);
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'read_at', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['community_notifications', 'community_moderators', 'community_images'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
