<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // New market-only outbox; never reinterpret or backfill legacy delivery rows.
        Schema::create('market_notification_outbox', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->string('event_key', 96);
            $table->string('event_type', 48);
            $table->string('channel', 32);
            $table->char('country_code', 2);
            $table->char('currency', 3);
            $table->char('recipient_fingerprint', 64)->nullable();
            $table->string('status', 24)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['order_id', 'event_key', 'channel'], 'market_notice_order_event_channel_uq');
            $table->index(['status', 'available_at', 'id'], 'market_notice_due_idx');
            $table->index(['status', 'lease_expires_at', 'id'], 'market_notice_lease_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('market_notification_outbox')
            && DB::table('market_notification_outbox')->exists()) {
            throw new RuntimeException('Notification history exists; refuse to drop the outbox.');
        }
        Schema::dropIfExists('market_notification_outbox');
    }
};
