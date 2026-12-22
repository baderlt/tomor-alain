<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('countries', function (Blueprint $table) {
            $table->char('code', 2)->primary();
            $table->char('currency', 3);
            $table->string('phone_prefix', 5);
            $table->boolean('is_active')->default(false);
            $table->decimal('shipping_fee', 13, 3)->nullable();
            $table->decimal('free_shipping_threshold', 13, 3)->nullable();
            $table->json('free_shipping_cities')->nullable();
            $table->timestamps();
        });

        $now = now();
        foreach ([['AE', 'AED', '+971'], ['QA', 'QAR', '+974'], ['OM', 'OMR', '+968']] as [$code, $currency, $prefix]) {
            DB::table('countries')->insert([
                'code' => $code, 'currency' => $currency, 'phone_prefix' => $prefix,
                'is_active' => $code === 'AE', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        // A missing row means no local price. Existing base prices and stock stay on the catalog.
        foreach (['product' => 'products', 'product_variant' => 'product_variants'] as $owner => $catalog) {
            Schema::create($owner.'_country_prices', function (Blueprint $table) use ($owner, $catalog) {
                $table->foreignId($owner.'_id')->constrained($catalog)->cascadeOnDelete();
                $table->char('country_code', 2);
                $table->foreign('country_code')->references('code')->on('countries')->restrictOnDelete();
                $table->decimal('price', 13, 3);
                $table->decimal('promo_price', 13, 3)->nullable();
                $table->primary([$owner.'_id', 'country_code']);
                $table->index(['country_code', 'price']);
            });
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->char('delivery_country_code', 2)->nullable();
            $table->foreign('delivery_country_code')->references('code')->on('countries')->restrictOnDelete();
            $table->index(['delivery_country_code', 'created_at']);
        });
    }

    public function down(): void
    {
        $configured = DB::table('countries')->whereNotNull('shipping_fee')
            ->orWhereNotNull('free_shipping_threshold')->orWhereNotNull('free_shipping_cities')
            ->orWhereNotIn('code', ['AE', 'QA', 'OM'])
            ->orWhere(fn ($query) => $query->where('code', 'AE')->where('is_active', false))
            ->orWhere(fn ($query) => $query->where('code', '!=', 'AE')->where('is_active', true));

        if ($configured->exists() || DB::table('orders')->whereNotNull('delivery_country_code')->exists()
            || DB::table('product_country_prices')->exists()
            || DB::table('product_variant_country_prices')->exists()) {
            throw new RuntimeException('Country data is in use. Disable STORE_MULTI_COUNTRY instead of dropping it.');
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['delivery_country_code']);
            $table->dropIndex(['delivery_country_code', 'created_at']);
            $table->dropColumn('delivery_country_code');
        });
        Schema::drop('product_variant_country_prices');
        Schema::drop('product_country_prices');
        Schema::drop('countries');
    }
};
