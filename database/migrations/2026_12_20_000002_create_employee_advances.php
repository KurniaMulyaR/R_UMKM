<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_advances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('employee_id')->constrained()->restrictOnDelete();
            $table->string('advance_number', 40);
            $table->date('advanced_on');
            $table->decimal('amount', 18, 2);
            $table->decimal('monthly_installment', 18, 2);
            $table->decimal('repaid_total', 18, 2)->default(0);
            $table->string('method', 16);
            $table->string('status', 12)->default('active');
            $table->string('note', 255)->nullable();
            $table->foreignUuid('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'advance_number']);
            $table->index(['tenant_id', 'employee_id', 'status']);
        });

        Schema::create('employee_advance_repayments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('employee_advance_id')->constrained('employee_advances')->cascadeOnDelete();
            $table->foreignUuid('payroll_item_id')->nullable()->constrained('payroll_items')->nullOnDelete();
            $table->decimal('amount', 18, 2);
            $table->date('paid_on');
            $table->string('source', 12);
            $table->foreignUuid('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('payroll_items', function (Blueprint $table) {
            $table->decimal('advance_deduction', 18, 2)->default(0)->after('deduction');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_items', function (Blueprint $table) {
            $table->dropColumn('advance_deduction');
        });
        Schema::dropIfExists('employee_advance_repayments');
        Schema::dropIfExists('employee_advances');
    }
};
