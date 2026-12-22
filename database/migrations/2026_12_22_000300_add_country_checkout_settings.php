<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('countries', function (Blueprint $table) {
            $table->decimal('exchange_rate', 16, 8)->nullable();
            $table->text('checkout_settings')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('countries')->whereNotNull('exchange_rate')->orWhereNotNull('checkout_settings')->exists()) {
            throw new RuntimeException('Country checkout settings are in use. Disable STORE_MULTI_COUNTRY instead.');
        }

        Schema::table('countries', function (Blueprint $table) {
            $table->dropColumn(['exchange_rate', 'checkout_settings']);
        });
    }
};
