<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_settings', function (Blueprint $table) {
            $table->string('reminder_asset_template', 512)->default('pengingat_servis_aset');
            $table->unsignedTinyInteger('reminder_asset_days_before')->default(3);
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_settings', function (Blueprint $table) {
            $table->dropColumn(['reminder_asset_template', 'reminder_asset_days_before']);
        });
    }
};
