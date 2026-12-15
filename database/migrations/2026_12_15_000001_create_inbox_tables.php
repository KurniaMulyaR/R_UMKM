<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('phone_number_id', 64)->nullable();
            $table->text('access_token')->nullable();
            $table->text('app_secret')->nullable();
            $table->string('verify_token', 64);
            $table->boolean('is_active')->default(false);
            $table->boolean('auto_reply_enabled')->default(false);
            $table->text('auto_reply_text')->nullable();
            $table->string('open_time', 5)->default('08:00');
            $table->string('close_time', 5)->default('17:00');
            $table->string('open_days', 20)->default('1,2,3,4,5,6');
            $table->unsignedSmallInteger('sla_minutes')->default(15);
            $table->timestamps();
        });

        Schema::create('inbox_conversations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 16)->default('whatsapp');
            $table->string('contact_id', 64);
            $table->string('contact_name')->nullable();
            $table->foreignUuid('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 12)->default('open');
            $table->string('label', 20)->nullable();
            $table->foreignUuid('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamp('awaiting_reply_since')->nullable();
            $table->timestamp('last_auto_reply_at')->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->string('last_message_preview', 160)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'channel', 'contact_id']);
            $table->index(['tenant_id', 'status', 'last_message_at']);
        });

        Schema::create('inbox_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->constrained('inbox_conversations')->cascadeOnDelete();
            $table->string('direction', 3);
            $table->string('type', 20)->default('text');
            $table->text('body');
            $table->string('external_id', 128)->nullable();
            $table->string('status', 16)->default('received');
            $table->string('error')->nullable();
            $table->foreignUuid('sent_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_auto')->default(false);
            $table->timestamps();
            $table->unique(['tenant_id', 'external_id']);
            $table->index(['conversation_id', 'created_at']);
        });

        Schema::create('inbox_quick_replies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('title', 80);
            $table->text('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_quick_replies');
        Schema::dropIfExists('inbox_messages');
        Schema::dropIfExists('inbox_conversations');
        Schema::dropIfExists('whatsapp_settings');
    }
};
