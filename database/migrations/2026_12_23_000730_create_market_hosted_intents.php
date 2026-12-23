<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('market_hosted_intents', function (Blueprint $t) {
            $t->foreignId('attempt_id')->primary()->constrained('market_payment_attempts')->restrictOnDelete();
            $t->string('state', 16); // queued, claiming, ready, unknown, paid
            $t->text('hosted_url')->nullable(); // encrypted; never log or expose through public endpoints
            $t->timestamp('claimed_at')->nullable();
            $t->timestamps();
            $t->index(['state','attempt_id'], 'mhi_sweep');
        });
    }

    public function down(): void
    {
        if (DB::table('market_hosted_intents')->exists()) {
            throw new RuntimeException('Disable hosted payments; existing merchant intents must be retained.');
        }
        Schema::drop('market_hosted_intents');
    }
};
