<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_assets', function (Blueprint $table) {
            $table->date('warranty_until')->nullable();
            $table->date('vehicle_tax_due')->nullable();
            $table->date('vehicle_permit_due')->nullable();
            $table->string('disposal_type', 16)->nullable();
            $table->decimal('disposal_proceeds', 18, 2)->default(0);
            $table->uuid('disposal_journal_entry_id')->nullable();
        });
        Schema::table('asset_maintenance_records', function (Blueprint $table) {
            $table->uuid('journal_entry_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('asset_maintenance_records', function (Blueprint $table) {
            $table->dropColumn('journal_entry_id');
        });
        Schema::table('business_assets', function (Blueprint $table) {
            $table->dropColumn(['warranty_until', 'vehicle_tax_due', 'vehicle_permit_due', 'disposal_type', 'disposal_proceeds', 'disposal_journal_entry_id']);
        });
    }
};
