<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custom_domains', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('domain', 190)->unique();
            $table->string('verify_token', 40);
            $table->string('status', 12)->default('pending');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->string('last_check_message', 255)->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('site_stats_daily', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->date('stat_date');
            $table->string('kind', 12);
            $table->string('product_key', 36)->default('');
            $table->string('source', 16)->default('langsung');
            $table->unsignedInteger('total')->default(0);
            $table->unique(['tenant_id', 'stat_date', 'kind', 'product_key', 'source'], 'site_stats_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_stats_daily');
        Schema::dropIfExists('custom_domains');
    }
};
