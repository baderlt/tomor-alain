<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('payment_provider_reference')->nullable()->unique()->after('payment_status');
            $table->string('payment_provider_transaction_id')->nullable()->unique()->after('payment_provider_reference');
            $table->text('payment_redirect_url')->nullable()->after('payment_provider_transaction_id');
            $table->string('payment_environment', 10)->nullable()->after('payment_redirect_url');
            $table->string('payment_region', 3)->nullable()->after('payment_environment');
            $table->timestamp('payment_initiated_at')->nullable()->after('payment_region');
            $table->timestamp('paid_at')->nullable()->after('payment_initiated_at');
        });

        if (! DB::table('payment_methods')->where('code', 'myfatoorah')->exists()) {
            DB::table('payment_methods')->insert([
                'code' => 'myfatoorah',
                'name' => 'MyFatoorah',
                'is_active' => false,
                'is_live' => false,
                'settings' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['payment_provider_reference']);
            $table->dropUnique(['payment_provider_transaction_id']);
            $table->dropColumn([
                'payment_provider_reference',
                'payment_provider_transaction_id',
                'payment_redirect_url',
                'payment_environment',
                'payment_region',
                'payment_initiated_at',
                'paid_at',
            ]);
        });
    }
};
