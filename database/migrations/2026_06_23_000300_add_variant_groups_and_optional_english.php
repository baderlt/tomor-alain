<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('name_en')->nullable()->change();
        });
        if (! Schema::hasColumn('products', 'variant_groups')) {
            Schema::table('products', function (Blueprint $table) {
                $table->json('variant_groups')->nullable()->after('has_variants');
            });
        }

        Schema::table('product_variants', function (Blueprint $table) {
            $table->string('name_en')->nullable()->change();
        });
        if (! Schema::hasColumn('product_variants', 'option_values')) {
            Schema::table('product_variants', function (Blueprint $table) {
                $table->json('option_values')->nullable()->after('name_en');
            });
        }
    }

    public function down(): void
    {
        DB::table('products')->whereNull('name_en')->update(['name_en' => '']);
        DB::table('product_variants')->whereNull('name_en')->update(['name_en' => '']);

        if (Schema::hasColumn('products', 'variant_groups')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('variant_groups');
            });
        }
        Schema::table('products', function (Blueprint $table) {
            $table->string('name_en')->nullable(false)->change();
        });

        if (Schema::hasColumn('product_variants', 'option_values')) {
            Schema::table('product_variants', function (Blueprint $table) {
                $table->dropColumn('option_values');
            });
        }
        Schema::table('product_variants', function (Blueprint $table) {
            $table->string('name_en')->nullable(false)->change();
        });
    }
};
