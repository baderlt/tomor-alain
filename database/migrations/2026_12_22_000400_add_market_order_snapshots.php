<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Nullable, no defaults or historical backfill. MySQL DDL autocommits, so
        // a retry after the second table fails must not re-add the first column.
        if (! Schema::hasColumn('orders', 'market_order_snapshot')) {
            Schema::table('orders', fn (Blueprint $t) => $t->longText('market_order_snapshot')->nullable());
        }
        if (! Schema::hasColumn('order_items', 'market_price_snapshot')) {
            Schema::table('order_items', fn (Blueprint $t) => $t->json('market_price_snapshot')->nullable());
        }
    }

    public function down(): void
    {
        $order = Schema::hasColumn('orders', 'market_order_snapshot');
        $line = Schema::hasColumn('order_items', 'market_price_snapshot');
        if (($order && DB::table('orders')->whereNotNull('market_order_snapshot')->exists())
            || ($line && DB::table('order_items')->whereNotNull('market_price_snapshot')->exists())) {
            throw new RuntimeException('Order history contains market snapshots. Disable the feature; do not drop its historical records.');
        }

        if ($line) {
            Schema::table('order_items', fn (Blueprint $t) => $t->dropColumn('market_price_snapshot'));
        }
        if ($order) {
            Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('market_order_snapshot'));
        }
    }
};