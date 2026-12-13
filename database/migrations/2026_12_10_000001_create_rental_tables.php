<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('name', 160);
            $table->string('category', 80)->nullable();
            $table->text('description')->nullable();
            $table->decimal('rate_hour', 18, 2)->nullable();
            $table->decimal('rate_day', 18, 2)->nullable();
            $table->decimal('rate_week', 18, 2)->nullable();
            $table->decimal('deposit_amount', 18, 2)->default(0);
            $table->decimal('replacement_value', 18, 2)->default(0);
            $table->string('late_fee_type', 12)->default('none');
            $table->decimal('late_fee_value', 18, 2)->default(0);
            $table->unsignedInteger('late_grace_minutes')->default(0);
            $table->decimal('late_fee_max', 18, 2)->nullable();
            $table->decimal('cleaning_fee', 18, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('rental_units', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('rental_item_id')->constrained()->cascadeOnDelete();
            $table->string('unit_code', 60);
            $table->string('serial_number', 120)->nullable();
            $table->string('condition_note', 255)->nullable();
            $table->string('status', 16)->default('available');
            $table->timestamps();
            $table->unique(['tenant_id', 'unit_code']);
            $table->index(['tenant_id', 'outlet_id', 'status']);
        });

        Schema::create('rentals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained()->cascadeOnDelete();
            $table->string('rental_number', 64);
            $table->string('status', 16)->default('booked');
            $table->foreignUuid('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('renter_name', 160);
            $table->string('renter_phone', 40)->nullable();
            $table->string('collateral', 255)->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('due_at');
            $table->timestamp('picked_up_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->string('rate_basis', 8)->default('day');
            $table->decimal('rental_fee', 18, 2)->default(0);
            $table->decimal('discount', 18, 2)->default(0);
            $table->decimal('deposit_held', 18, 2)->default(0);
            $table->decimal('late_fee', 18, 2)->default(0);
            $table->decimal('condition_charges', 18, 2)->default(0);
            $table->decimal('deposit_refunded', 18, 2)->default(0);
            $table->decimal('extra_collected', 18, 2)->default(0);
            $table->string('pickup_method', 16)->nullable();
            $table->string('settle_method', 16)->nullable();
            $table->text('pickup_condition_note')->nullable();
            $table->text('notes')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->foreignUuid('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'outlet_id', 'rental_number']);
            $table->index(['tenant_id', 'outlet_id', 'status']);
        });

        Schema::create('rental_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('rental_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('rental_item_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('rental_unit_id')->constrained()->restrictOnDelete();
            $table->string('item_name', 160);
            $table->string('unit_code', 60);
            $table->decimal('rate', 18, 2);
            $table->unsignedInteger('periods')->default(1);
            $table->decimal('line_fee', 18, 2);
            $table->decimal('deposit_amount', 18, 2)->default(0);
            $table->decimal('replacement_value', 18, 2)->default(0);
            $table->decimal('cleaning_fee', 18, 2)->default(0);
            $table->string('late_fee_type', 12)->default('none');
            $table->decimal('late_fee_value', 18, 2)->default(0);
            $table->unsignedInteger('late_grace_minutes')->default(0);
            $table->decimal('late_fee_max', 18, 2)->nullable();
            $table->string('return_condition', 16)->nullable();
            $table->string('return_note', 255)->nullable();
            $table->decimal('late_charge', 18, 2)->default(0);
            $table->decimal('condition_charge', 18, 2)->default(0);
            $table->timestamps();
            $table->index(['tenant_id', 'rental_id']);
            $table->index(['tenant_id', 'rental_unit_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_lines');
        Schema::dropIfExists('rentals');
        Schema::dropIfExists('rental_units');
        Schema::dropIfExists('rental_items');
    }
};
