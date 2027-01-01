<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_gateway_charges', function (Blueprint $table) {
            $table->string('refund_status', 12)->nullable();
            $table->string('provider_refund_id', 96)->nullable();
            $table->string('refund_reason', 120)->nullable();
            $table->string('refund_error', 200)->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->uuid('refunded_by_user_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_gateway_charges', function (Blueprint $table) {
            $table->dropColumn(['refund_status', 'provider_refund_id', 'refund_reason', 'refund_error', 'refunded_at', 'refunded_by_user_id']);
        });
    }
};
