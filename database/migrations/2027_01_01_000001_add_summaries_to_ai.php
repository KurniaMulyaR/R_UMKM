<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_settings', function (Blueprint $table) {
            $table->boolean('summary_daily')->default(false);
            $table->boolean('summary_weekly')->default(false);
            $table->string('summary_email')->nullable();
        });
        Schema::create('ai_summaries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->index();
            $table->string('kind', 10);
            $table->date('period_from');
            $table->date('period_to');
            $table->text('content');
            $table->text('figures');
            $table->string('source', 10)->default('plain');
            $table->timestamp('emailed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'kind', 'period_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_summaries');
        Schema::table('ai_settings', function (Blueprint $table) {
            $table->dropColumn(['summary_daily', 'summary_weekly', 'summary_email']);
        });
    }
};
