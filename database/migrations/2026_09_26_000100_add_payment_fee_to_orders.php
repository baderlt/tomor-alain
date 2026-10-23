<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('payment_fee_percentage', 5, 2)->default(0)->after('shipping_total');
            $table->decimal('payment_fee_amount', 12, 2)->default(0)->after('payment_fee_percentage');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['payment_fee_percentage', 'payment_fee_amount']);
        });
    }
};
