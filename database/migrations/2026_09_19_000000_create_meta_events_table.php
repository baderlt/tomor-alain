<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->string('pixel_id', 40);
            $table->string('event_name', 40);
            $table->foreignId('order_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unique(['order_id', 'event_name']);
            $table->longText('payload');
            $table->boolean('capi_enabled')->default(false);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('browser_claimed_at')->nullable();
            $table->timestamps();
            $table->index(['capi_enabled', 'sent_at', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_events');
    }
};
