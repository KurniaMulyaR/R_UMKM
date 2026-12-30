<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('community_resources', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('author_name', 80);
            $table->string('business_name', 120)->nullable();
            $table->string('kind', 10);
            $table->string('category', 24);
            $table->string('title', 160);
            $table->string('description', 400);
            $table->text('body')->nullable();
            $table->string('url', 300)->nullable();
            $table->boolean('permission_granted')->default(false);
            $table->string('status', 10)->default('pending');
            $table->string('review_note', 300)->nullable();
            $table->uuid('reviewed_by_user_id')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedInteger('use_count')->default(0);
            $table->timestamps();
            $table->index(['status', 'kind', 'category']);
        });

        Schema::create('community_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 10);
            $table->string('title', 160);
            $table->text('description');
            $table->string('city', 80)->nullable();
            $table->string('venue', 200)->nullable();
            $table->string('link', 300)->nullable();
            $table->timestamp('starts_at');
            $table->unsignedInteger('capacity')->nullable();
            $table->string('status', 10)->default('scheduled');
            $table->timestamp('reminder_sent_at')->nullable();
            $table->uuid('created_by_user_id')->nullable();
            $table->timestamps();
            $table->index(['status', 'starts_at']);
        });

        Schema::create('community_event_rsvps', function (Blueprint $table) {
            $table->uuid('event_id');
            $table->uuid('user_id');
            $table->uuid('tenant_id');
            $table->timestamp('created_at')->nullable();
            $table->primary(['event_id', 'user_id']);
            $table->index('tenant_id');
        });
    }

    public function down(): void
    {
        foreach (['community_event_rsvps', 'community_events', 'community_resources'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
