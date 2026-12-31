<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spotlight_campaigns', function (Blueprint $table) {
            $table->timestamp('newsletter_sent_at')->nullable();
            $table->timestamp('social_distributed_at')->nullable();
            $table->timestamp('ad_drafted_at')->nullable();
        });
        Schema::table('spotlight_entries', function (Blueprint $table) {
            $table->uuid('social_post_id')->nullable();
            $table->uuid('ad_campaign_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('spotlight_entries', function (Blueprint $table) {
            $table->dropColumn(['social_post_id', 'ad_campaign_id']);
        });
        Schema::table('spotlight_campaigns', function (Blueprint $table) {
            $table->dropColumn(['newsletter_sent_at', 'social_distributed_at', 'ad_drafted_at']);
        });
    }
};
