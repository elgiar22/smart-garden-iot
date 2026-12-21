<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_connection_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('event_type', 32);
            $table->string('sleep_mode', 24)->nullable();
            $table->unsignedInteger('sleep_sec')->nullable();
            $table->smallInteger('wifi_rssi')->nullable();
            $table->unsignedInteger('buffered_count')->default(0);
            $table->string('ip_address', 45)->nullable();
            $table->json('details')->nullable();
            $table->boolean('is_synthetic')->default(false);
            $table->dateTime('occurred_at');

            $table->index(['device_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_connection_events');
    }
};
