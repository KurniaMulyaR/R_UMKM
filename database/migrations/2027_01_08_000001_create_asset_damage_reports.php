<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_damage_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('business_asset_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('reported_by_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('description', 1000);
            $table->string('photo_path', 255)->nullable();
            $table->string('status', 16)->default('open');
            $table->string('resolution_note', 500)->nullable();
            $table->timestamp('taken_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignUuid('handled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'status', 'created_at']);
            $table->index(['tenant_id', 'business_asset_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_damage_reports');
    }
};
