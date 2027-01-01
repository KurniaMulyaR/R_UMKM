<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable();
            $table->string('provider', 12);
            $table->string('direction', 3);
            $table->string('endpoint', 120);
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->boolean('ok')->default(true);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('error', 200)->nullable();
            $table->timestamp('created_at');
            $table->index(['provider', 'created_at']);
            $table->index(['ok', 'created_at']);
            $table->index(['tenant_id', 'created_at']);
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->string('province', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('province');
        });
        Schema::dropIfExists('integration_logs');
    }
};
