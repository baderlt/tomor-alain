<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const AMOUNTS = [
        'orders' => ['subtotal', 'shipping_total', 'payment_fee_amount', 'discount_total', 'total'],
        'order_items' => ['unit_price', 'line_total'],
    ];

    private const ZERO_DEFAULTS = ['shipping_total', 'payment_fee_amount', 'discount_total'];

    public function up(): void
    {
        $this->resizeAmounts(3);
    }

    public function down(): void
    {
        foreach (self::AMOUNTS as $table => $columns) {
            $query = DB::table($table);
            foreach ($columns as $column) {
                $query->orWhereRaw("$column <> ROUND($column, 2)");
            }
            if ($query->exists()) {
                throw new RuntimeException('Cannot reduce precision while order amounts contain thousandths.');
            }
        }

        $this->resizeAmounts(2);
    }

    private function resizeAmounts(int $scale): void
    {
        // SQLite uses NUMERIC for both definitions. Avoid rebuilding tables with live FKs.
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            return;
        }

        $precision = 10 + $scale;
        foreach (self::AMOUNTS as $table => $columns) {
            // Combine MySQL changes to avoid copying the entire orders table five times.
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $modifications = [];
                foreach ($columns as $column) {
                    $default = in_array($column, self::ZERO_DEFAULTS, true) ? ' DEFAULT 0' : '';
                    $modifications[] = "MODIFY `$column` DECIMAL($precision,$scale) NOT NULL$default";
                }
                $name = DB::connection()->getQueryGrammar()->wrapTable($table);
                DB::statement("ALTER TABLE $name ".implode(', ', $modifications));

                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($columns, $precision, $scale) {
                foreach ($columns as $column) {
                    $definition = $blueprint->decimal($column, $precision, $scale);
                    if (in_array($column, self::ZERO_DEFAULTS, true)) {
                        $definition->default(0);
                    }
                    $definition->change();
                }
            });
        }
    }
};
