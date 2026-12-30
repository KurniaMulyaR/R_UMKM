<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('web_orders', function (Blueprint $table): void {
            $table->foreignUuid('sale_id')->nullable()->after('status')->constrained('sales')->nullOnDelete();
            $table->foreignUuid('customer_id')->nullable()->after('sale_id')->constrained('customers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('web_orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('sale_id');
            $table->dropConstrainedForeignId('customer_id');
        });
    }
};
