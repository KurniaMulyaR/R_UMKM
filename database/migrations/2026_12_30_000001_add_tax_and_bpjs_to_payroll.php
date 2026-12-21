<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('employment_type', 16)->default('tetap');
            $table->string('ptkp_status', 8)->default('TK/0');
            $table->string('npwp', 32)->nullable();
            $table->boolean('bpjs_kesehatan_enrolled')->default(false);
            $table->boolean('bpjs_tk_enrolled')->default(false);
            $table->string('bpjs_kesehatan_number', 32)->nullable();
            $table->string('bpjs_tk_number', 32)->nullable();
        });

        Schema::table('payroll_items', function (Blueprint $table) {
            $table->decimal('taxable_gross', 18, 2)->default(0);
            $table->decimal('bpjs_kes_employee', 18, 2)->default(0);
            $table->decimal('bpjs_jht_employee', 18, 2)->default(0);
            $table->decimal('bpjs_jp_employee', 18, 2)->default(0);
            $table->decimal('bpjs_kes_company', 18, 2)->default(0);
            $table->decimal('bpjs_jht_company', 18, 2)->default(0);
            $table->decimal('bpjs_jp_company', 18, 2)->default(0);
            $table->decimal('bpjs_jkk_company', 18, 2)->default(0);
            $table->decimal('bpjs_jkm_company', 18, 2)->default(0);
            $table->decimal('pph21', 18, 2)->default(0);
            $table->decimal('pph21_override', 18, 2)->nullable();
            $table->string('pph21_method', 16)->nullable();
            $table->decimal('pph21_rate', 7, 4)->nullable();
            $table->string('ptkp_status', 8)->nullable();
            $table->string('tax_warning', 190)->nullable();
        });

        Schema::create('payroll_remittances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('payroll_run_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 24);
            $table->decimal('amount', 18, 2);
            $table->date('due_on');
            $table->date('paid_on');
            $table->string('payment_method', 24);
            $table->string('reference', 120)->nullable();
            $table->foreignUuid('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['payroll_run_id', 'kind']);
        });

        Schema::create('payroll_parameters', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('key', 32)->unique();
            $table->text('value');
            $table->foreignUuid('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_parameters');
        Schema::dropIfExists('payroll_remittances');
        Schema::table('payroll_items', function (Blueprint $table) {
            $table->dropColumn(['taxable_gross', 'bpjs_kes_employee', 'bpjs_jht_employee', 'bpjs_jp_employee', 'bpjs_kes_company', 'bpjs_jht_company', 'bpjs_jp_company',
                'bpjs_jkk_company', 'bpjs_jkm_company', 'pph21', 'pph21_override', 'pph21_method', 'pph21_rate', 'ptkp_status', 'tax_warning']);
        });
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['employment_type', 'ptkp_status', 'npwp', 'bpjs_kesehatan_enrolled', 'bpjs_tk_enrolled', 'bpjs_kesehatan_number', 'bpjs_tk_number']);
        });
    }
};
