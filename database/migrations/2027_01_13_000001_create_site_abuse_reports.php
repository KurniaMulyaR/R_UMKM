<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_abuse_reports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('reason', 24);
            $table->string('detail', 500)->nullable();
            $table->string('contact', 120)->nullable();
            $table->string('reporter_hash', 64);
            $table->string('status', 16)->default('new');
            $table->text('admin_note')->nullable();
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
            $table->index(['tenant_id', 'reporter_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_abuse_reports');
    }
};
