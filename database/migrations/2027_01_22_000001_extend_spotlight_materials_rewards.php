<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spotlight_entries', function (Blueprint $table) {
            $table->text('story_text')->nullable();
            $table->string('poster_headline', 80)->nullable();
            $table->string('material_source', 10)->default('template');
            $table->timestamp('notified_at')->nullable();
        });
        Schema::table('spotlight_objections', function (Blueprint $table) {
            $table->text('recheck_result')->nullable();
            $table->timestamp('rechecked_at')->nullable();
        });
        Schema::table('spotlight_campaigns', function (Blueprint $table) {
            $table->timestamp('announced_at')->nullable();
        });
        Schema::create('spotlight_rewards', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('entry_id')->constrained('spotlight_entries')->cascadeOnDelete();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 24);
            $table->string('description', 200);
            $table->decimal('cost_idr', 14, 2)->default(0);
            $table->string('status', 10)->default('granted');
            $table->foreignUuid('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spotlight_rewards');
        Schema::table('spotlight_campaigns', fn (Blueprint $table) => $table->dropColumn('announced_at'));
        Schema::table('spotlight_objections', fn (Blueprint $table) => $table->dropColumn(['recheck_result', 'rechecked_at']));
        Schema::table('spotlight_entries', fn (Blueprint $table) => $table->dropColumn(['story_text', 'poster_headline', 'material_source', 'notified_at']));
    }
};
