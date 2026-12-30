<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('web_orders', function (Blueprint $table): void {
            $table->string('public_token', 48)->nullable()->unique()->after('number');
            $table->timestamp('paid_at')->nullable()->after('completed_at');
            $table->unsignedBigInteger('paid_amount')->nullable()->after('paid_at');
        });
        Schema::table('payment_gateway_charges', function (Blueprint $table): void {
            $table->uuid('web_order_id')->nullable()->after('portal_link_id');
            $table->index(['tenant_id', 'web_order_id']);
        });
    }

    public function down(): void
    {
        Schema::table('payment_gateway_charges', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'web_order_id']);
            $table->dropColumn('web_order_id');
        });
        Schema::table('web_orders', function (Blueprint $table): void {
            $table->dropColumn(['public_token', 'paid_at', 'paid_amount']);
        });
    }
};
