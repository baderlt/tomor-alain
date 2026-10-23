<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->text('payment_metadata')->nullable()->after('payment_provider_transaction_id');
            $table->string('postal_code', 32)->nullable()->after('address');
        });
        foreach (['tabby' => 'Tabby', 'tamara' => 'Tamara'] as $code => $name) {
            if (! DB::table('payment_methods')->where('code', $code)->exists()) {
                DB::table('payment_methods')->insert([
                    'code' => $code, 'name' => $name, 'is_active' => false,
                    'is_live' => false, 'settings' => null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Keep configured methods and encrypted credentials on rollback.
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['payment_metadata', 'postal_code']));
    }
};
