<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('market_notification_outbox', function (Blueprint $t) {
            // NULL = legacy simulation forever. Do not promote historical queued records on activation.
            $t->string('transport', 24)->nullable();
            $t->char('provider_account', 34)->nullable();
            $t->char('provider_sid', 34)->nullable()->unique();
        });
    }
    public function down(): void
    {
        if (DB::table('market_notification_outbox')->whereNotNull('transport')->exists()) {
            throw new RuntimeException('Provider notification history exists; refusing rollback.');
        }
        Schema::table('market_notification_outbox', function (Blueprint $t) {
            $t->dropUnique(['provider_sid']);
            $t->dropColumn(['transport','provider_account','provider_sid']);
        });
    }
};
