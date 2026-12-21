<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\Device;
use App\Models\DeviceConfig;
use App\Models\TelemetryReading;
use Carbon\CarbonImmutable;

class AlertEvaluator
{
    private const MANAGED_SENSOR_TYPES = [
        'dht_fault',
        'soil_fault',
        'temp_high',
        'temp_low',
        'humidity_high',
        'humidity_low',
        'soil_dry',
        'soil_wet',
    ];

    /**
     * Evaluate sensor thresholds and fault conditions using the canonical rules shared with firmware.
     *
     * @return array{
     *   conditions: list<array{type: string, severity: string, fingerprint: string, title: string, message: string, metric_value: ?float}>,
     *   alert_level: string,
     *   recommended_sleep_sec: int,
     *   computed_fault_flags: int
     * }
     */
    public function evaluate(
        ?float $temperatureC,
        ?float $humidityPct,
        ?int $soilRaw,
        ?float $soilPct,
        DeviceConfig $config,
        int $reportedFaultFlags = 0,
    ): array {
        $bits = config('smart_garden.sensor_fault_bits');
        $faultFlags = $reportedFaultFlags;
        $conditions = [];

        $dhtFailed = $temperatureC === null || $humidityPct === null || (($faultFlags & $bits['dht_read_failed']) !== 0);
        $dhtOutOfRange = ! $dhtFailed && ($temperatureC < -10.0 || $temperatureC > 70.0 || $humidityPct < 0.0 || $humidityPct > 100.0);

        if ($dhtFailed || $dhtOutOfRange) {
            $faultFlags |= $dhtFailed ? $bits['dht_read_failed'] : $bits['dht_out_of_range'];
            $conditions[] = [
                'type' => 'dht_fault',
                'severity' => 'critical',
                'fingerprint' => 'sensor:dht_fault',
                'title' => 'DHT11 Sensor Fault Detected',
                'message' => $dhtFailed
                    ? 'DHT11 failed to return valid temperature/humidity values.'
                    : sprintf('DHT11 returned out-of-range measurements (T=%.1f°C, H=%.1f%%).', $temperatureC, $humidityPct),
                'metric_value' => $temperatureC,
            ];
        } else {
            if ($temperatureC >= $config->temp_crit_high) {
                $conditions[] = [
                    'type' => 'temp_high',
                    'severity' => 'critical',
                    'fingerprint' => 'threshold:temp_high',
                    'title' => 'Critical High Temperature',
                    'message' => sprintf('Temperature %.1f°C exceeded critical threshold %.1f°C.', $temperatureC, $config->temp_crit_high),
                    'metric_value' => $temperatureC,
                ];
            } elseif ($temperatureC >= $config->temp_warn_high) {
                $conditions[] = [
                    'type' => 'temp_high',
                    'severity' => 'warning',
                    'fingerprint' => 'threshold:temp_high',
                    'title' => 'Elevated Temperature',
                    'message' => sprintf('Temperature %.1f°C exceeded warning threshold %.1f°C.', $temperatureC, $config->temp_warn_high),
                    'metric_value' => $temperatureC,
                ];
            } elseif ($temperatureC <= $config->temp_crit_low) {
                $conditions[] = [
                    'type' => 'temp_low',
                    'severity' => 'critical',
                    'fingerprint' => 'threshold:temp_low',
                    'title' => 'Critical Low Temperature',
                    'message' => sprintf('Temperature %.1f°C dropped below critical threshold %.1f°C.', $temperatureC, $config->temp_crit_low),
                    'metric_value' => $temperatureC,
                ];
            } elseif ($temperatureC <= $config->temp_warn_low) {
                $conditions[] = [
                    'type' => 'temp_low',
                    'severity' => 'warning',
                    'fingerprint' => 'threshold:temp_low',
                    'title' => 'Low Temperature Warning',
                    'message' => sprintf('Temperature %.1f°C dropped below warning threshold %.1f°C.', $temperatureC, $config->temp_warn_low),
                    'metric_value' => $temperatureC,
                ];
            }

            if ($humidityPct >= $config->humidity_crit_high) {
                $conditions[] = [
                    'type' => 'humidity_high',
                    'severity' => 'critical',
                    'fingerprint' => 'threshold:humidity_high',
                    'title' => 'Critical High Humidity',
                    'message' => sprintf('Humidity %.1f%% exceeded critical threshold %.1f%%.', $humidityPct, $config->humidity_crit_high),
                    'metric_value' => $humidityPct,
                ];
            } elseif ($humidityPct >= $config->humidity_warn_high) {
                $conditions[] = [
                    'type' => 'humidity_high',
                    'severity' => 'warning',
                    'fingerprint' => 'threshold:humidity_high',
                    'title' => 'High Humidity Warning',
                    'message' => sprintf('Humidity %.1f%% exceeded warning threshold %.1f%%.', $humidityPct, $config->humidity_warn_high),
                    'metric_value' => $humidityPct,
                ];
            } elseif ($humidityPct <= $config->humidity_crit_low) {
                $conditions[] = [
                    'type' => 'humidity_low',
                    'severity' => 'critical',
                    'fingerprint' => 'threshold:humidity_low',
                    'title' => 'Critical Low Humidity',
                    'message' => sprintf('Humidity %.1f%% dropped below critical threshold %.1f%%.', $humidityPct, $config->humidity_crit_low),
                    'metric_value' => $humidityPct,
                ];
            } elseif ($humidityPct <= $config->humidity_warn_low) {
                $conditions[] = [
                    'type' => 'humidity_low',
                    'severity' => 'warning',
                    'fingerprint' => 'threshold:humidity_low',
                    'title' => 'Low Humidity Warning',
                    'message' => sprintf('Humidity %.1f%% dropped below warning threshold %.1f%%.', $humidityPct, $config->humidity_warn_low),
                    'metric_value' => $humidityPct,
                ];
            }
        }

        $soilFault = $soilRaw === null || $soilRaw <= 0 || $soilRaw >= 4095 || (($faultFlags & $bits['soil_adc_fault']) !== 0);
        if ($soilFault) {
            $faultFlags |= $bits['soil_adc_fault'];
            $conditions[] = [
                'type' => 'soil_fault',
                'severity' => 'critical',
                'fingerprint' => 'sensor:soil_fault',
                'title' => 'Soil Moisture Sensor Fault',
                'message' => $soilRaw === null
                    ? 'Soil moisture reading was missing.'
                    : sprintf('Soil ADC reading %d hit rail boundary (open/short circuit suspected).', $soilRaw),
                'metric_value' => $soilRaw !== null ? (float) $soilRaw : null,
            ];
        } elseif ($soilPct !== null) {
            if ($soilPct <= $config->soil_crit_low) {
                $conditions[] = [
                    'type' => 'soil_dry',
                    'severity' => 'critical',
                    'fingerprint' => 'threshold:soil_dry',
                    'title' => 'Critical Dry Soil',
                    'message' => sprintf('Calibrated soil moisture %.1f%% fell below critical threshold %.1f%%.', $soilPct, $config->soil_crit_low),
                    'metric_value' => $soilPct,
                ];
            } elseif ($soilPct <= $config->soil_warn_low) {
                $conditions[] = [
                    'type' => 'soil_dry',
                    'severity' => 'warning',
                    'fingerprint' => 'threshold:soil_dry',
                    'title' => 'Low Soil Moisture',
                    'message' => sprintf('Calibrated soil moisture %.1f%% fell below warning threshold %.1f%%.', $soilPct, $config->soil_warn_low),
                    'metric_value' => $soilPct,
                ];
            } elseif ($soilPct >= $config->soil_warn_high) {
                $conditions[] = [
                    'type' => 'soil_wet',
                    'severity' => 'warning',
                    'fingerprint' => 'threshold:soil_wet',
                    'title' => 'Soil Oversaturated',
                    'message' => sprintf('Calibrated soil moisture %.1f%% exceeded upper threshold %.1f%%.', $soilPct, $config->soil_warn_high),
                    'metric_value' => $soilPct,
                ];
            }
        }

        $alertLevel = 'normal';
        foreach ($conditions as $condition) {
            if ($condition['severity'] === 'critical') {
                $alertLevel = 'critical';
                break;
            }
            if ($condition['severity'] === 'warning') {
                $alertLevel = 'warning';
            }
        }

        return [
            'conditions' => $conditions,
            'alert_level' => $alertLevel,
            'recommended_sleep_sec' => $config->sleepIntervalForSeverity($alertLevel),
            'computed_fault_flags' => $faultFlags,
        ];
    }

    /**
     * Synchronize persistent backend alerts for a FRESH (non-stale) telemetry reading.
     * Backend is the single system of record; edge notified_channels are merged onto the
     * deduplicated alert row to prevent duplicate alerts.
     *
     * @param  array{conditions: list<array{type: string, severity: string, fingerprint: string, title: string, message: string, metric_value: ?float}>}  $evaluation
     * @param  list<string>  $notifiedChannels
     */
    public function syncActiveAlerts(
        Device $device,
        TelemetryReading $reading,
        array $evaluation,
        CarbonImmutable $now,
        array $notifiedChannels = [],
    ): void {
        $activeTypes = [];

        foreach ($evaluation['conditions'] as $condition) {
            $activeTypes[] = $condition['type'];

            $existing = Alert::query()
                ->where('device_id', $device->id)
                ->where('fingerprint', $condition['fingerprint'])
                ->whereIn('status', ['active', 'acknowledged'])
                ->latest('triggered_at')
                ->first();

            if ($existing !== null) {
                $mergedChannels = array_values(array_unique(array_merge(
                    $existing->notified_channels ?? [],
                    $notifiedChannels,
                )));

                $escalated = $existing->severity === 'warning' && $condition['severity'] === 'critical';

                $existing->forceFill([
                    'telemetry_reading_id' => $reading->id,
                    'severity' => $condition['severity'],
                    'status' => $escalated ? 'active' : $existing->status,
                    'title' => $condition['title'],
                    'message' => $condition['message'],
                    'metric_value' => $condition['metric_value'],
                    'notified_channels' => $mergedChannels,
                    'last_seen_at' => $now,
                    'occurrence_count' => $existing->occurrence_count + 1,
                ])->save();

                continue;
            }

            Alert::create([
                'device_id' => $device->id,
                'telemetry_reading_id' => $reading->id,
                'type' => $condition['type'],
                'severity' => $condition['severity'],
                'status' => 'active',
                'source' => 'backend',
                'fingerprint' => $condition['fingerprint'],
                'title' => $condition['title'],
                'message' => $condition['message'],
                'metric_value' => $condition['metric_value'],
                'notified_channels' => array_values(array_unique($notifiedChannels)),
                'is_synthetic' => $reading->is_synthetic,
                'triggered_at' => $reading->recorded_at ?? $now,
                'last_seen_at' => $now,
                'occurrence_count' => 1,
            ]);
        }

        // Auto-resolve previously open sensor/threshold alerts that have now recovered
        Alert::query()
            ->where('device_id', $device->id)
            ->whereIn('type', self::MANAGED_SENSOR_TYPES)
            ->whereNotIn('type', $activeTypes)
            ->whereIn('status', ['active', 'acknowledged'])
            ->update([
                'status' => 'resolved',
                'resolved_at' => $now,
            ]);
    }
}
