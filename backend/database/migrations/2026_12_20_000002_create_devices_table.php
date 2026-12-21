<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table): void {
            $table->id();
            $table->string('uid', 64)->unique();
            $table->string('name', 120);
            $table->string('location', 120)->nullable();
            $table->text('notes')->nullable();
            $table->string('firmware_version', 32)->nullable();
            $table->char('api_token_hash', 64)->nullable()->unique();
            $table->string('token_prefix', 16)->nullable();
            $table->dateTime('token_last_used_at')->nullable();
            $table->dateTime('token_revoked_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_synthetic')->default(false);
            $table->dateTime('last_seen_at')->nullable();
            $table->dateTime('last_sync_at')->nullable();
            $table->dateTime('last_reading_at')->nullable();
            $table->string('last_reported_state', 24)->default('unknown');
            $table->string('last_sleep_mode', 24)->nullable();
            $table->unsignedInteger('expected_sleep_sec')->nullable();
            $table->unsignedInteger('offline_grace_sec')->default(120);
            $table->smallInteger('last_rssi')->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->timestamps();

            $table->index(['is_active', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
    }
};
