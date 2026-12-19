<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_settings', function (Blueprint $table) {
            $table->boolean('reminder_enabled')->default(false);
            $table->string('reminder_installment_template', 512)->default('pengingat_cicilan');
            $table->string('reminder_rental_template', 512)->default('pengingat_sewa');
            $table->string('reminder_language', 10)->default('id');
            $table->unsignedTinyInteger('reminder_installment_days_before')->default(2);
            $table->unsignedTinyInteger('reminder_rental_days_before')->default(1);
            $table->unsignedTinyInteger('reminder_send_hour')->default(8);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('reminders_opt_out')->default(false);
        });

        Schema::create('reminder_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16);
            $table->uuid('reference_id');
            $table->string('kind', 12);
            $table->string('status', 10);
            $table->unsignedTinyInteger('attempts')->default(1);
            $table->string('external_id', 128)->nullable();
            $table->string('error')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'type', 'reference_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reminder_logs');
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('reminders_opt_out');
        });
        Schema::table('whatsapp_settings', function (Blueprint $table) {
            $table->dropColumn(['reminder_enabled', 'reminder_installment_template', 'reminder_rental_template', 'reminder_language', 'reminder_installment_days_before', 'reminder_rental_days_before', 'reminder_send_hour']);
        });
    }
};
