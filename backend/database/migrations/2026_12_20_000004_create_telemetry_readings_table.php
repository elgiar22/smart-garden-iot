<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telemetry_readings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('client_reading_id', 128);

            // Never fabricate recorded_at when device clock is missing or unreliable
            $table->dateTime('recorded_at')->nullable();
            $table->string('raw_device_timestamp', 64)->nullable();
            $table->string('timestamp_status', 20)->default('verified');
            $table->dateTime('received_at');

            $table->boolean('is_buffered')->default(false);
            $table->boolean('is_stale')->default(false);
            $table->boolean('is_synthetic')->default(false);

            $table->decimal('temperature_c', 5, 2)->nullable();
            $table->decimal('humidity_pct', 5, 2)->nullable();
            $table->unsignedSmallInteger('soil_raw')->nullable();
            $table->decimal('soil_pct', 5, 2)->nullable();
            $table->unsignedSmallInteger('potentiometer_raw')->nullable();

            $table->unsignedTinyInteger('health_score')->nullable();
            $table->string('health_status', 20)->default('unknown');
            $table->string('health_summary', 255)->nullable();
            $table->json('health_breakdown')->nullable();

            $table->string('alert_level', 20)->default('normal');
            $table->unsignedInteger('sensor_fault_flags')->default(0);
            $table->unsignedInteger('config_version_used')->nullable();
            $table->smallInteger('wifi_rssi')->nullable();
            $table->unsignedInteger('sleep_sec_applied')->nullable();
            $table->unsignedTinyInteger('firmware_health_score')->nullable();

            $table->unique(['device_id', 'client_reading_id'], 'telemetry_device_client_uid_unique');
            $table->index(['device_id', 'recorded_at']);
            $table->index(['device_id', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telemetry_readings');
    }
};
