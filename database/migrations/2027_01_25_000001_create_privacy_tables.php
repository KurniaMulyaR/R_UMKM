<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->timestamp('deletion_scheduled_at')->nullable();
            $table->string('deletion_reason', 300)->nullable();
        });

        Schema::create('data_subject_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('requester_name', 120);
            $table->string('requester_contact', 160);
            $table->string('store_hint', 160)->nullable();
            $table->string('kind', 16);
            $table->text('details');
            $table->string('status', 12)->default('received');
            $table->text('handler_note')->nullable();
            $table->timestamp('due_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'due_at']);
        });

        Schema::create('data_breach_incidents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title', 160);
            $table->text('description');
            $table->timestamp('detected_at');
            $table->timestamp('notify_deadline_at');
            $table->uuid('tenant_id')->nullable();
            $table->string('status', 12)->default('open');
            $table->timestamp('notified_at')->nullable();
            $table->unsignedInteger('notified_count')->default(0);
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'notify_deadline_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_breach_incidents');
        Schema::dropIfExists('data_subject_requests');
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['deletion_scheduled_at', 'deletion_reason']);
        });
    }
};
