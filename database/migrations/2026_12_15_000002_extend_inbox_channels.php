<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_settings', function (Blueprint $table) {
            $table->boolean('owner_notify_enabled')->default(false);
            $table->string('owner_notify_phone', 32)->nullable();
            $table->string('owner_notify_template', 512)->nullable();
            $table->string('owner_notify_language', 10)->default('id');
            $table->string('owner_notify_keywords')->nullable();
            $table->unsignedSmallInteger('owner_notify_interval_minutes')->default(30);
            $table->timestamp('last_owner_notify_at')->nullable();
            $table->boolean('digest_enabled')->default(false);
            $table->string('digest_email')->nullable();
            $table->timestamp('last_digest_at')->nullable();
            $table->boolean('ai_enabled')->default(false);
            $table->text('ai_api_key')->nullable();
            $table->boolean('meta_enabled')->default(false);
            $table->text('page_access_token')->nullable();
            $table->string('fb_page_id', 64)->nullable();
            $table->string('ig_account_id', 64)->nullable();
        });

        Schema::table('inbox_conversations', function (Blueprint $table) {
            $table->string('reference_id', 128)->nullable();
        });

        Schema::table('inbox_messages', function (Blueprint $table) {
            $table->string('media_id', 128)->nullable();
            $table->text('media_url')->nullable();
            $table->string('media_mime', 100)->nullable();
            $table->string('media_name', 190)->nullable();
            $table->string('media_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('inbox_messages', function (Blueprint $table) {
            $table->dropColumn(['media_id', 'media_url', 'media_mime', 'media_name', 'media_path']);
        });
        Schema::table('inbox_conversations', function (Blueprint $table) {
            $table->dropColumn('reference_id');
        });
        Schema::table('whatsapp_settings', function (Blueprint $table) {
            $table->dropColumn([
                'owner_notify_enabled', 'owner_notify_phone', 'owner_notify_template', 'owner_notify_language', 'owner_notify_keywords',
                'owner_notify_interval_minutes', 'last_owner_notify_at', 'digest_enabled', 'digest_email', 'last_digest_at',
                'ai_enabled', 'ai_api_key', 'meta_enabled', 'page_access_token', 'fb_page_id', 'ig_account_id',
            ]);
        });
    }
};
