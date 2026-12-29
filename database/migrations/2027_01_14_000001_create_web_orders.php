<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('web_orders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('number', 24);
            $table->string('customer_name', 120);
            $table->string('customer_phone', 24);
            $table->string('note', 300)->nullable();
            $table->unsignedBigInteger('total')->default(0);
            $table->string('status', 16)->default('new');
            $table->string('owner_note', 300)->nullable();
            $table->string('submitter_hash', 64);
            $table->foreignUuid('handled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'status', 'created_at']);
        });

        Schema::create('web_order_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('web_order_id')->constrained('web_orders')->cascadeOnDelete();
            $table->uuid('product_id')->nullable();
            $table->string('name', 190);
            $table->unsignedBigInteger('unit_price');
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('line_total');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_order_items');
        Schema::dropIfExists('web_orders');
    }
};
