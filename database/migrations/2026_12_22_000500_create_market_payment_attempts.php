<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        Schema::create('market_payment_attempts', function (Blueprint $t) use ($mysql) {
            $t->id();
            $t->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $t->uuid('public_id')->unique('mpa_public_id_unique');
            $t->unsignedInteger('attempt_number');
            $t->uuid('idempotency_key');
            $t->char('country_code', 2);
            $t->char('currency', 3);
            $t->decimal('amount', 13, 3);

            $t->string('provider', 24);
            $t->string('mode', 16);
            $t->string('region', 8);
            $t->char('account_id', 64); // Opaque, non-secret account binding derived by the gateway policy.
            foreach (['provider_reference', 'provider_payment_id'] as $name) {
                $column = $t->string($name, 128)->nullable();
                if ($mysql) {
                    $column->charset('ascii')->collation('ascii_bin'); // External identifiers are case-sensitive.
                }
            }

            $t->string('status', 24)->default('pending');
            $t->string('simulated_state', 24)->default('pending');
            $t->boolean('reconciliation_required')->default(false);
            $t->string('last_event_id', 96)->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->unsignedTinyInteger('active_slot')->nullable(); // 1 = current; NULL keeps unlimited retired history.
            $t->timestamps();
            $scope = ['provider', 'mode', 'region', 'account_id'];
            $t->unique(['order_id','attempt_number'], 'mpa_sequence_unique');
            $t->unique(['order_id','idempotency_key'], 'mpa_order_key_unique');
            $t->unique(['order_id','active_slot'], 'mpa_one_current');
            $t->unique([...$scope, 'provider_reference'], 'mpa_scope_reference_unique');
            $t->unique([...$scope, 'provider_payment_id'], 'mpa_scope_payment_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('market_payment_attempts')->exists()) {
            throw new RuntimeException('Payment attempt history exists. Disable the feature without deleting its reconciliation records.');
        }
        Schema::drop('market_payment_attempts');
    }
};
