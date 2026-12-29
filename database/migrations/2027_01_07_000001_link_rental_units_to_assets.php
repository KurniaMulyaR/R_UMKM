<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_units', function (Blueprint $table) {
            $table->foreignUuid('business_asset_id')->nullable()->unique()->constrained('business_assets')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rental_units', function (Blueprint $table) {
            $table->dropConstrainedForeignId('business_asset_id');
        });
    }
};
