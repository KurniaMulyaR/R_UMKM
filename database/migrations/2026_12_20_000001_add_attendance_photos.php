<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->string('in_photo_path', 255)->nullable()->after('out_longitude');
            $table->string('out_photo_path', 255)->nullable()->after('in_photo_path');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropColumn(['in_photo_path', 'out_photo_path']);
        });
    }
};
