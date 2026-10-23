<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_images', function (Blueprint $table) {
            $table->index(['product_id', 'is_primary', 'sort_order'], 'product_images_lookup_idx');
        });
        Schema::table('banners', function (Blueprint $table) {
            $table->index(['position', 'is_active', 'sort_order'], 'banners_visible_sort_idx');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->index('created_at', 'orders_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropIndex('orders_created_idx'));
        Schema::table('banners', fn (Blueprint $table) => $table->dropIndex('banners_visible_sort_idx'));
        Schema::table('product_images', fn (Blueprint $table) => $table->dropIndex('product_images_lookup_idx'));
    }
};
