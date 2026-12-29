<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custom_domains', function (Blueprint $table): void {
            $table->string('source', 16)->default('own')->after('domain');
            $table->string('registrar', 60)->nullable()->after('source');
            $table->date('expires_on')->nullable()->after('registrar');
        });

        Schema::create('site_service_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 24);
            $table->string('status', 16)->default('new');
            $table->json('payload')->nullable();
            $table->text('identity_encrypted')->nullable();
            $table->unsignedBigInteger('quoted_price')->nullable();
            $table->text('admin_note')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
            $table->index(['tenant_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_service_requests');
        Schema::table('custom_domains', function (Blueprint $table): void {
            $table->dropColumn(['source', 'registrar', 'expires_on']);
        });
    }
};
