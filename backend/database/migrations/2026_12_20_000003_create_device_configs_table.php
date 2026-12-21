<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_configs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('device_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->string('operating_profile', 24)->default('power_saving');

            // Adaptive deep sleep intervals (seconds)
            $table->unsignedInteger('sleep_normal_sec')->default(900);
            $table->unsignedInteger('sleep_warning_sec')->default(300);
            $table->unsignedInteger('sleep_critical_sec')->default(120);

            // Provisional soil moisture calibration bounds (12-bit ESP32 ADC: 0..4095)
            $table->unsignedSmallInteger('soil_dry_raw')->default(3200);
            $table->unsignedSmallInteger('soil_wet_raw')->default(1200);
            $table->boolean('soil_calibration_verified')->default(false);
            $table->dateTime('soil_calibration_verified_at')->nullable();
            $table->string('soil_calibration_notes', 255)->nullable();

            // Temperature thresholds (C)
            $table->decimal('temp_warn_low', 5, 2)->default(12.00);
            $table->decimal('temp_warn_high', 5, 2)->default(32.00);
            $table->decimal('temp_crit_low', 5, 2)->default(5.00);
            $table->decimal('temp_crit_high', 5, 2)->default(38.00);

            // Humidity thresholds (%)
            $table->decimal('humidity_warn_low', 5, 2)->default(30.00);
            $table->decimal('humidity_warn_high', 5, 2)->default(80.00);
            $table->decimal('humidity_crit_low', 5, 2)->default(20.00);
            $table->decimal('humidity_crit_high', 5, 2)->default(90.00);

            // Calibrated soil moisture thresholds (%)
            $table->decimal('soil_warn_low', 5, 2)->default(35.00);
            $table->decimal('soil_crit_low', 5, 2)->default(20.00);
            $table->decimal('soil_warn_high', 5, 2)->default(85.00);

            // Explainable Plant Health Score heuristic weights (sum to 100)
            $table->unsignedTinyInteger('weight_soil')->default(50);
            $table->unsignedTinyInteger('weight_temp')->default(30);
            $table->unsignedTinyInteger('weight_humidity')->default(20);

            // Edge notification channels & cooldown
            $table->boolean('email_enabled')->default(true);
            $table->boolean('telegram_enabled')->default(true);
            $table->boolean('ntfy_enabled')->default(true);
            $table->unsignedInteger('alert_cooldown_sec')->default(1800);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_configs');
    }
};
