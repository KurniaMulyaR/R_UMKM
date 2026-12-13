<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installment_contracts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained()->cascadeOnDelete();
            $table->string('contract_number', 64);
            $table->string('status', 16)->default('pending');
            $table->foreignUuid('customer_id')->constrained()->restrictOnDelete();
            $table->string('occupation', 160)->nullable();
            $table->string('income_note', 160)->nullable();
            $table->string('guarantor', 255)->nullable();
            $table->text('notes')->nullable();
            $table->decimal('cash_price', 18, 2);
            $table->decimal('down_payment', 18, 2)->default(0);
            $table->decimal('financed_amount', 18, 2);
            $table->unsignedSmallInteger('tenor_months');
            $table->decimal('margin_rate_year', 8, 3);
            $table->decimal('margin_total', 18, 2);
            $table->decimal('total_payable', 18, 2);
            $table->date('first_due_date');
            $table->unsignedSmallInteger('restructure_count')->default(0);
            $table->foreignUuid('sale_id')->nullable()->constrained('sales')->nullOnDelete();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('reject_reason')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'contract_number']);
            $table->index(['tenant_id', 'outlet_id', 'status']);
        });

        Schema::create('installment_contract_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('contract_id')->constrained('installment_contracts')->cascadeOnDelete();
            $table->foreignUuid('product_variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->string('name_snapshot', 255);
            $table->decimal('quantity', 18, 4);
            $table->decimal('unit_price', 18, 2);
            $table->decimal('line_total', 18, 2);
            $table->timestamps();
        });

        Schema::create('installment_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('contract_id')->constrained('installment_contracts')->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->date('due_date');
            $table->decimal('principal_amount', 18, 2);
            $table->decimal('margin_amount', 18, 2);
            $table->decimal('amount', 18, 2);
            $table->string('status', 12)->default('pending');
            $table->string('late_reason', 12)->nullable();
            $table->string('late_note')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['contract_id', 'sequence']);
            $table->index(['tenant_id', 'status', 'due_date']);
        });

        Schema::create('installment_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('contract_id')->constrained('installment_contracts')->cascadeOnDelete();
            $table->foreignUuid('schedule_id')->nullable()->constrained('installment_schedules')->nullOnDelete();
            $table->foreignUuid('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->string('kind', 16);
            $table->string('receipt_number', 80);
            $table->decimal('amount', 18, 2);
            $table->decimal('fine_amount', 18, 2)->default(0);
            $table->decimal('margin_discount', 18, 2)->default(0);
            $table->string('method', 32);
            $table->timestamp('received_at');
            $table->timestamps();
            $table->unique(['tenant_id', 'receipt_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('installment_payments');
        Schema::dropIfExists('installment_schedules');
        Schema::dropIfExists('installment_contract_items');
        Schema::dropIfExists('installment_contracts');
    }
};
