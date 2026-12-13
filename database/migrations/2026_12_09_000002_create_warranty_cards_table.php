<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warranty_cards', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('product_variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->string('serial_number', 120);
            $table->string('buyer_name', 160);
            $table->string('buyer_phone', 32);
            $table->string('buyer_address', 1000)->nullable();
            $table->date('warranty_starts_on');
            $table->unsignedSmallInteger('warranty_months')->default(0);
            $table->date('warranty_until')->nullable();
            $table->string('status', 16)->default('active');
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'product_variant_id', 'serial_number'], 'warranty_cards_serial_unique');
            $table->index(['tenant_id', 'outlet_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warranty_cards');
    }
};
