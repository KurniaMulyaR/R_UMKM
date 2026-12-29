<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_assets', function (Blueprint $table) {
            $table->foreignUuid('responsible_employee_id')->nullable()->after('location')->constrained('employees')->nullOnDelete();
        });

        Schema::create('asset_attachments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('business_asset_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16)->default('photo');
            $table->string('original_name', 190);
            $table->string('path', 255);
            $table->string('mime', 64);
            $table->unsignedInteger('size');
            $table->foreignUuid('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'business_asset_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_attachments');
        Schema::table('business_assets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('responsible_employee_id');
        });
    }
};
