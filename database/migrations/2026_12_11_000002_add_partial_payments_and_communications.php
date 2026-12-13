<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('installment_schedules', function (Blueprint $table) {
            $table->decimal('paid_amount', 18, 2)->default(0)->after('amount');
            $table->decimal('paid_principal', 18, 2)->default(0)->after('paid_amount');
            $table->decimal('paid_margin', 18, 2)->default(0)->after('paid_principal');
            $table->decimal('fine_paid', 18, 2)->default(0)->after('paid_margin');
        });

        Schema::create('installment_communications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('contract_id')->constrained('installment_contracts')->cascadeOnDelete();
            $table->foreignUuid('schedule_id')->nullable()->constrained('installment_schedules')->nullOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('channel', 16);
            $table->string('note', 500);
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->index(['contract_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('installment_communications');
        Schema::table('installment_schedules', function (Blueprint $table) {
            $table->dropColumn(['paid_amount', 'paid_principal', 'paid_margin', 'fine_paid']);
        });
    }
};
