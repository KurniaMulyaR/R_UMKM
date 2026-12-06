<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('products')->where('track_stock', false)->update(['product_type' => 'menu']);
    }

    public function down(): void
    {
        DB::table('products')->where('product_type', 'menu')->update(['product_type' => 'stocked']);
    }
};
