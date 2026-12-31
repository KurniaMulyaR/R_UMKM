<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('community_images', function (Blueprint $table) {
            $table->uuid('reply_id')->nullable()->after('post_id');
            $table->index('reply_id');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('community_email_optin')->default(false);
        });
        Schema::table('community_notifications', function (Blueprint $table) {
            $table->timestamp('emailed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('community_notifications', fn (Blueprint $table) => $table->dropColumn('emailed_at'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('community_email_optin'));
        Schema::table('community_images', function (Blueprint $table) {
            $table->dropIndex(['reply_id']);
            $table->dropColumn('reply_id');
        });
    }
};
