<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_channels', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->boolean('is_active')->default(false);
            $table->text('settings')->nullable();
            $table->timestamps();
        });

        Schema::create('order_notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 40);
            $table->string('event', 40);
            $table->string('status', 20)->default('pending')->index();
            $table->string('external_id')->nullable()->index();
            $table->string('error_code', 100)->nullable();
            $table->timestamp('attempted_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['order_id', 'channel', 'event'], 'order_notification_delivery_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_notification_deliveries');
        Schema::dropIfExists('notification_channels');
    }
};
