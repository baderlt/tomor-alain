<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('available_in_ae')->default(true);
            $table->boolean('available_in_qa')->default(true);
            $table->boolean('available_in_om')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn([
            'available_in_ae', 'available_in_qa', 'available_in_om',
        ]));
    }
};
