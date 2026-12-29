<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_stocktakes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->string('status', 12)->default('open');
            $table->text('note')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignUuid('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'status', 'created_at']);
        });

        Schema::create('asset_stocktake_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('asset_stocktake_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('business_asset_id')->constrained()->cascadeOnDelete();
            $table->string('asset_name', 160);
            $table->string('asset_code', 32);
            $table->string('expected_location', 160)->nullable();
            $table->boolean('found')->nullable();
            $table->string('condition', 16)->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->unique(['asset_stocktake_id', 'business_asset_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_stocktake_items');
        Schema::dropIfExists('asset_stocktakes');
    }
};
