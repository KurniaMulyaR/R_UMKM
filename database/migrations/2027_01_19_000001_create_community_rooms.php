<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('community_rooms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 80);
            $table->string('description', 300);
            $table->string('kind', 8);
            $table->string('label', 80);
            $table->string('status', 10)->default('pending');
            $table->string('invite_code', 12)->unique();
            $table->string('review_note', 300)->nullable();
            $table->uuid('created_by_user_id')->nullable();
            $table->uuid('created_by_tenant_id')->nullable();
            $table->timestamps();
            $table->index('status');
        });

        Schema::create('community_room_members', function (Blueprint $table) {
            $table->uuid('room_id');
            $table->uuid('user_id');
            $table->uuid('tenant_id');
            $table->string('role', 8)->default('member');
            $table->timestamp('created_at')->nullable();
            $table->primary(['room_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::table('community_posts', function (Blueprint $table) {
            $table->uuid('room_id')->nullable()->after('tenant_id');
            $table->index(['room_id', 'last_activity_at']);
        });
    }

    public function down(): void
    {
        Schema::table('community_posts', function (Blueprint $table) {
            $table->dropIndex(['room_id', 'last_activity_at']);
            $table->dropColumn('room_id');
        });
        Schema::dropIfExists('community_room_members');
        Schema::dropIfExists('community_rooms');
    }
};
