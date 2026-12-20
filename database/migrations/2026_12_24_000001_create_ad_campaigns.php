<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_campaigns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 120);
            $table->string('objective', 16);
            $table->string('status', 16)->default('draft');
            $table->string('tracking_code', 24);
            $table->string('voucher_code', 40)->nullable();
            $table->decimal('daily_budget', 18, 2);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('target_area', 160)->nullable();
            $table->unsignedTinyInteger('age_min')->default(18);
            $table->unsignedTinyInteger('age_max')->default(55);
            $table->string('interests', 255)->nullable();
            $table->string('headline', 120)->nullable();
            $table->text('creative_text')->nullable();
            $table->string('meta_campaign_ref', 80)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'tracking_code']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('ad_spend_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('ad_campaigns')->cascadeOnDelete();
            $table->date('spend_date');
            $table->decimal('amount', 18, 2);
            $table->unsignedInteger('impressions')->default(0);
            $table->unsignedInteger('clicks')->default(0);
            $table->unsignedInteger('results')->default(0);
            $table->timestamps();
            $table->unique(['campaign_id', 'spend_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_spend_entries');
        Schema::dropIfExists('ad_campaigns');
    }
};
