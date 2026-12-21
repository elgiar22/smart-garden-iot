<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceConfig extends Model
{
    protected $fillable = [
        'device_id',
        'version',
        'operating_profile',
        'sleep_normal_sec',
        'sleep_warning_sec',
        'sleep_critical_sec',
        'soil_dry_raw',
        'soil_wet_raw',
        'soil_calibration_verified',
        'soil_calibration_verified_at',
        'soil_calibration_notes',
        'temp_warn_low',
        'temp_warn_high',
        'temp_crit_low',
        'temp_crit_high',
        'humidity_warn_low',
        'humidity_warn_high',
        'humidity_crit_low',
        'humidity_crit_high',
        'soil_warn_low',
        'soil_crit_low',
        'soil_warn_high',
        'weight_soil',
        'weight_temp',
        'weight_humidity',
        'email_enabled',
        'telegram_enabled',
        'ntfy_enabled',
        'alert_cooldown_sec',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'sleep_normal_sec' => 'integer',
            'sleep_warning_sec' => 'integer',
            'sleep_critical_sec' => 'integer',
            'soil_dry_raw' => 'integer',
            'soil_wet_raw' => 'integer',
            'soil_calibration_verified' => 'boolean',
            'soil_calibration_verified_at' => 'datetime',
            'temp_warn_low' => 'float',
            'temp_warn_high' => 'float',
            'temp_crit_low' => 'float',
            'temp_crit_high' => 'float',
            'humidity_warn_low' => 'float',
            'humidity_warn_high' => 'float',
            'humidity_crit_low' => 'float',
            'humidity_crit_high' => 'float',
            'soil_warn_low' => 'float',
            'soil_crit_low' => 'float',
            'soil_warn_high' => 'float',
            'weight_soil' => 'integer',
            'weight_temp' => 'integer',
            'weight_humidity' => 'integer',
            'email_enabled' => 'boolean',
            'telegram_enabled' => 'boolean',
            'ntfy_enabled' => 'boolean',
            'alert_cooldown_sec' => 'integer',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public static function defaultsForProfile(string $profile = 'power_saving'): array
    {
        $profiles = config('smart_garden.profiles');
        $selected = $profiles[$profile] ?? $profiles['power_saving'];

        return [
            'operating_profile' => array_key_exists($profile, $profiles) ? $profile : 'power_saving',
            'sleep_normal_sec' => $selected['sleep_normal_sec'],
            'sleep_warning_sec' => $selected['sleep_warning_sec'],
            'sleep_critical_sec' => $selected['sleep_critical_sec'],
            'soil_dry_raw' => (int) config('smart_garden.soil_calibration.provisional_dry_raw', 3200),
            'soil_wet_raw' => (int) config('smart_garden.soil_calibration.provisional_wet_raw', 1200),
            'soil_calibration_verified' => false,
            'soil_calibration_verified_at' => null,
            'soil_calibration_notes' => 'Provisional defaults pending physical sensor calibration.',
            'temp_warn_low' => 12.0,
            'temp_warn_high' => 32.0,
            'temp_crit_low' => 5.0,
            'temp_crit_high' => 38.0,
            'humidity_warn_low' => 30.0,
            'humidity_warn_high' => 80.0,
            'humidity_crit_low' => 20.0,
            'humidity_crit_high' => 90.0,
            'soil_warn_low' => 35.0,
            'soil_crit_low' => 20.0,
            'soil_warn_high' => 85.0,
            'weight_soil' => 50,
            'weight_temp' => 30,
            'weight_humidity' => 20,
            'email_enabled' => true,
            'telegram_enabled' => true,
            'ntfy_enabled' => true,
            'alert_cooldown_sec' => $profile === 'demo' ? 120 : 1800,
        ];
    }

    public function sleepIntervalForSeverity(string $severity): int
    {
        return match ($severity) {
            'critical' => $this->sleep_critical_sec,
            'warning' => $this->sleep_warning_sec,
            default => $this->sleep_normal_sec,
        };
    }

    /**
     * Compact, versioned remote config payload retrieved by ESP32
     * BEFORE evaluating sensor readings, health scores, alerts, and sleep duration.
     */
    public function toDevicePayload(): array
    {
        return [
            'config_version' => $this->version,
            'operating_profile' => $this->operating_profile,
            'sleep' => [
                'normal_sec' => $this->sleep_normal_sec,
                'warning_sec' => $this->sleep_warning_sec,
                'critical_sec' => $this->sleep_critical_sec,
            ],
            'soil_calibration' => [
                'dry_raw' => $this->soil_dry_raw,
                'wet_raw' => $this->soil_wet_raw,
                'verified' => $this->soil_calibration_verified,
                'provisional' => ! $this->soil_calibration_verified,
                'verified_at' => $this->soil_calibration_verified_at?->toIso8601String(),
                'notes' => $this->soil_calibration_notes,
            ],
            'thresholds' => [
                'temperature_c' => [
                    'warn_low' => $this->temp_warn_low,
                    'warn_high' => $this->temp_warn_high,
                    'crit_low' => $this->temp_crit_low,
                    'crit_high' => $this->temp_crit_high,
                ],
                'humidity_pct' => [
                    'warn_low' => $this->humidity_warn_low,
                    'warn_high' => $this->humidity_warn_high,
                    'crit_low' => $this->humidity_crit_low,
                    'crit_high' => $this->humidity_crit_high,
                ],
                'soil_pct' => [
                    'crit_low' => $this->soil_crit_low,
                    'warn_low' => $this->soil_warn_low,
                    'warn_high' => $this->soil_warn_high,
                ],
            ],
            'health_score' => [
                'weights' => [
                    'soil' => $this->weight_soil,
                    'temp' => $this->weight_temp,
                    'humidity' => $this->weight_humidity,
                ],
                'bands' => [
                    'healthy_min' => 75,
                    'warning_min' => 45,
                ],
                'heuristic_disclaimer' => config('smart_garden.health_score.disclaimer'),
            ],
            'notifications' => [
                'email_enabled' => $this->email_enabled,
                'telegram_enabled' => $this->telegram_enabled,
                'ntfy_enabled' => $this->ntfy_enabled,
                'cooldown_sec' => $this->alert_cooldown_sec,
            ],
            'tls_policy' => [
                'verified_tls_required' => (bool) config('smart_garden.security.device_tls_verification_required', true),
                'allow_insecure_fallback_in_production' => false,
            ],
            'alert_ownership' => config('smart_garden.alert_ownership'),
            'server_time' => now()->toIso8601String(),
        ];
    }
}
