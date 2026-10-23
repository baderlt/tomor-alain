<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->index(['is_active', 'created_at'], 'products_active_created_idx');
            $table->index(['is_active', 'stock'], 'products_active_stock_idx');
            $table->index(['name_fr', 'is_active'], 'products_name_fr_active_idx');
            $table->index(['name_ar', 'is_active'], 'products_name_ar_active_idx');
            $table->index(['name_en', 'is_active'], 'products_name_en_active_idx');
            $table->index(['is_active', 'is_featured', 'stock'], 'products_admin_filter_idx');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->index(['product_id', 'is_active', 'stock'], 'variants_product_active_stock_idx');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->index(['name_fr', 'is_active'], 'categories_name_fr_active_idx');
            $table->index(['name_ar', 'is_active'], 'categories_name_ar_active_idx');
            $table->index(['name_en', 'is_active'], 'categories_name_en_active_idx');
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropIndex('categories_name_en_active_idx');
            $table->dropIndex('categories_name_ar_active_idx');
            $table->dropIndex('categories_name_fr_active_idx');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropIndex('variants_product_active_stock_idx');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_admin_filter_idx');
            $table->dropIndex('products_name_en_active_idx');
            $table->dropIndex('products_name_ar_active_idx');
            $table->dropIndex('products_name_fr_active_idx');
            $table->dropIndex('products_active_stock_idx');
            $table->dropIndex('products_active_created_idx');
        });
    }
};
