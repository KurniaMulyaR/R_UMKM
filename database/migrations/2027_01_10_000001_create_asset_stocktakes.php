<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('asset_stocktakes')) {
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
        }

        if (! Schema::hasTable('asset_stocktake_items')) {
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
            });
        }

        // MySQL limits identifier names to 64 characters. Keep this short and
        // repair a table left behind if a previous migration run failed midway.
        if (! Schema::hasIndex('asset_stocktake_items', 'asset_stk_items_asset_asset_uq', 'unique')) {
            Schema::table('asset_stocktake_items', function (Blueprint $table) {
                $table->unique(['asset_stocktake_id', 'business_asset_id'], 'asset_stk_items_asset_asset_uq');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_stocktake_items');
        Schema::dropIfExists('asset_stocktakes');
    }
};
