<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DeviceConfig;
use App\Models\DeviceConnectionEvent;
use App\Models\DeviceDiagnostic;
use App\Models\TelemetryReading;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class TelemetryIngestionService
{
    public function __construct(
        private readonly TimestampResolver $timestampResolver,
        private readonly PlantHealthCalculator $healthCalculator,
        private readonly AlertEvaluator $alertEvaluator,
        private readonly DevicePresenceService $presenceService,
    ) {}

    /**
     * Ingest a single telemetry payload with idempotency, non-fabricated timestamps,
     * stale-buffer isolation, and consistent health/alert rules.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *   client_reading_id: string,
     *   status: 'created'|'duplicate',
     *   reading_id: int,
     *   is_stale: bool,
     *   timestamp_status: string,
     *   health_score: ?int,
     *   health_status: string,
     *   alert_level: string,
     *   recommended_sleep_sec: int,
     *   reading: TelemetryReading
     * }
     */
    public function ingestSingle(
        Device $device,
        array $payload,
        ?string $clientIp = null,
        bool $recordConnectionEvent = true,
    ): array {
        $now = CarbonImmutable::now();
        $config = $device->config ?? $this->ensureConfig($device);
        $clientReadingId = (string) $payload['client_reading_id'];

        // Fast idempotency check
        $existing = TelemetryReading::query()
            ->where('device_id', $device->id)
            ->where('client_reading_id', $clientReadingId)
            ->first();

        if ($existing !== null) {
            return [
                'client_reading_id' => $clientReadingId,
                'status' => 'duplicate',
                'reading_id' => $existing->id,
                'is_stale' => $existing->is_stale,
                'timestamp_status' => $existing->timestamp_status,
                'health_score' => $existing->health_score,
                'health_status' => $existing->health_status,
                'alert_level' => $existing->alert_level,
                'recommended_sleep_sec' => $config->sleepIntervalForSeverity($existing->alert_level),
                'reading' => $existing,
            ];
        }

        $timeInfo = $this->timestampResolver->resolve($payload['recorded_at'] ?? null, $now);
        $isBuffered = (bool) ($payload['is_buffered'] ?? false);
        $expectedSleep = (int) ($device->expected_sleep_sec ?? $config->sleep_normal_sec);
        $lastReadingAt = $device->last_reading_at !== null ? CarbonImmutable::instance($device->last_reading_at) : null;

        $isStale = $this->timestampResolver->isStale(
            $timeInfo['recorded_at'],
            $now,
            $isBuffered,
            $lastReadingAt,
            $expectedSleep,
        );

        $tempC = isset($payload['temperature_c']) && $payload['temperature_c'] !== null ? (float) $payload['temperature_c'] : null;
        $humidityPct = isset($payload['humidity_pct']) && $payload['humidity_pct'] !== null ? (float) $payload['humidity_pct'] : null;
        $soilRaw = isset($payload['soil_raw']) && $payload['soil_raw'] !== null ? (int) $payload['soil_raw'] : null;
        $potRaw = isset($payload['potentiometer_raw']) && $payload['potentiometer_raw'] !== null ? (int) $payload['potentiometer_raw'] : null;
        $reportedFaults = (int) ($payload['sensor_fault_flags'] ?? 0);
        $firmwareHealthScore = isset($payload['firmware_health_score']) && $payload['firmware_health_score'] !== null
            ? (int) $payload['firmware_health_score']
            : null;

        $health = $this->healthCalculator->evaluate($tempC, $humidityPct, $soilRaw, $config, $reportedFaults);
        $alertEval = $this->alertEvaluator->evaluate(
            $tempC,
            $humidityPct,
            $soilRaw,
            $health['soil_pct'],
            $config,
            $reportedFaults,
        );

        $sleepApplied = isset($payload['sleep_sec_applied']) && $payload['sleep_sec_applied'] !== null
            ? (int) $payload['sleep_sec_applied']
            : $alertEval['recommended_sleep_sec'];

        $notifiedChannels = is_array($payload['notified_channels'] ?? null)
            ? array_values(array_filter($payload['notified_channels'], fn ($c) => is_string($c) && $c !== ''))
            : [];

        try {
            $reading = DB::transaction(function () use (
                $device,
                $config,
                $payload,
                $clientReadingId,
                $timeInfo,
                $now,
                $isBuffered,
                $isStale,
                $tempC,
                $humidityPct,
                $soilRaw,
                $potRaw,
                $health,
                $alertEval,
                $sleepApplied,
                $firmwareHealthScore,
                $notifiedChannels,
                $clientIp,
                $recordConnectionEvent,
            ): TelemetryReading {
                $reading = TelemetryReading::create([
                    'device_id' => $device->id,
                    'client_reading_id' => $clientReadingId,
                    'recorded_at' => $timeInfo['recorded_at'],
                    'raw_device_timestamp' => $timeInfo['raw_device_timestamp'],
                    'timestamp_status' => $timeInfo['timestamp_status'],
                    'received_at' => $now,
                    'is_buffered' => $isBuffered,
                    'is_stale' => $isStale,
                    'is_synthetic' => (bool) ($payload['is_synthetic'] ?? $device->is_synthetic),
                    'temperature_c' => $tempC,
                    'humidity_pct' => $humidityPct,
                    'soil_raw' => $soilRaw,
                    'soil_pct' => $health['soil_pct'],
                    'potentiometer_raw' => $potRaw,
                    'health_score' => $health['health_score'],
                    'health_status' => $health['health_status'],
                    'health_summary' => $health['health_summary'],
                    'health_breakdown' => $health['health_breakdown'],
                    'alert_level' => $alertEval['alert_level'],
                    'sensor_fault_flags' => $alertEval['computed_fault_flags'],
                    'config_version_used' => isset($payload['config_version_used']) ? (int) $payload['config_version_used'] : null,
                    'wifi_rssi' => isset($payload['wifi_rssi']) ? (int) $payload['wifi_rssi'] : null,
                    'sleep_sec_applied' => $sleepApplied,
                    'firmware_health_score' => $firmwareHealthScore,
                ]);

                // Audit drift between firmware-computed and backend-computed health scores
                if (
                    $firmwareHealthScore !== null
                    && $health['health_score'] !== null
                    && abs($firmwareHealthScore - $health['health_score']) > 2
                ) {
                    DeviceDiagnostic::create([
                        'device_id' => $device->id,
                        'level' => 'warning',
                        'code' => 'HEALTH_SCORE_DRIFT',
                        'message' => sprintf(
                            'Firmware reported health score %d while canonical backend calculation yielded %d (config v%d).',
                            $firmwareHealthScore,
                            $health['health_score'],
                            $config->version,
                        ),
                        'context' => [
                            'client_reading_id' => $clientReadingId,
                            'firmware_health_score' => $firmwareHealthScore,
                            'backend_health_score' => $health['health_score'],
                            'config_version_used' => $payload['config_version_used'] ?? null,
                            'backend_config_version' => $config->version,
                        ],
                        'occurred_at' => $timeInfo['recorded_at'],
                        'timestamp_status' => $timeInfo['timestamp_status'],
                        'received_at' => $now,
                        'is_synthetic' => $reading->is_synthetic,
                    ]);
                }

                // Always refresh device contact timestamps (the device just spoke to us)
                $deviceUpdates = [
                    'last_seen_at' => $now,
                    'last_sync_at' => $now,
                    'token_last_used_at' => $now,
                ];

                if ($clientIp !== null) {
                    $deviceUpdates['last_ip'] = $clientIp;
                }
                if (isset($payload['firmware_version']) && is_string($payload['firmware_version'])) {
                    $deviceUpdates['firmware_version'] = $payload['firmware_version'];
                }

                // ONLY fresh (non-stale) readings advance current device state, sleep expectation, and active alerts!
                if (! $isStale) {
                    $candidateReadingAt = $timeInfo['recorded_at'] ?? $now;
                    if ($device->last_reading_at === null || $candidateReadingAt->greaterThanOrEqualTo($device->last_reading_at)) {
                        $deviceUpdates['last_reading_at'] = $candidateReadingAt;
                    }

                    $deviceUpdates['last_sleep_mode'] = $alertEval['alert_level'];
                    $deviceUpdates['expected_sleep_sec'] = $sleepApplied;
                    $deviceUpdates['last_reported_state'] = ($payload['entering_sleep'] ?? false) ? 'sleeping' : 'online';

                    if (isset($payload['wifi_rssi'])) {
                        $deviceUpdates['last_rssi'] = (int) $payload['wifi_rssi'];
                    }

                    $this->alertEvaluator->syncActiveAlerts($device, $reading, $alertEval, $now, $notifiedChannels);
                }

                $device->forceFill($deviceUpdates)->save();
                $this->presenceService->resolveOfflineAlert($device, $now);

                if ($recordConnectionEvent) {
                    DeviceConnectionEvent::create([
                        'device_id' => $device->id,
                        'event_type' => $isBuffered ? 'buffered_sync' : 'telemetry_sync',
                        'sleep_mode' => $isStale ? $device->last_sleep_mode : $alertEval['alert_level'],
                        'sleep_sec' => $isStale ? $device->expected_sleep_sec : $sleepApplied,
                        'wifi_rssi' => isset($payload['wifi_rssi']) ? (int) $payload['wifi_rssi'] : $device->last_rssi,
                        'buffered_count' => $isBuffered ? 1 : 0,
                        'ip_address' => $clientIp,
                        'details' => [
                            'client_reading_id' => $clientReadingId,
                            'is_stale' => $isStale,
                            'timestamp_status' => $timeInfo['timestamp_status'],
                        ],
                        'is_synthetic' => $reading->is_synthetic,
                        'occurred_at' => $now,
                    ]);
                }

                return $reading;
            });
        } catch (QueryException $e) {
            // Handle concurrent duplicate race condition cleanly via unique constraint
            $duplicate = TelemetryReading::query()
                ->where('device_id', $device->id)
                ->where('client_reading_id', $clientReadingId)
                ->first();

            if ($duplicate !== null) {
                return [
                    'client_reading_id' => $clientReadingId,
                    'status' => 'duplicate',
                    'reading_id' => $duplicate->id,
                    'is_stale' => $duplicate->is_stale,
                    'timestamp_status' => $duplicate->timestamp_status,
                    'health_score' => $duplicate->health_score,
                    'health_status' => $duplicate->health_status,
                    'alert_level' => $duplicate->alert_level,
                    'recommended_sleep_sec' => $config->sleepIntervalForSeverity($duplicate->alert_level),
                    'reading' => $duplicate,
                ];
            }

            throw $e;
        }

        return [
            'client_reading_id' => $clientReadingId,
            'status' => 'created',
            'reading_id' => $reading->id,
            'is_stale' => $isStale,
            'timestamp_status' => $timeInfo['timestamp_status'],
            'health_score' => $reading->health_score,
            'health_status' => $reading->health_status,
            'alert_level' => $reading->alert_level,
            'recommended_sleep_sec' => $alertEval['recommended_sleep_sec'],
            'reading' => $reading,
        ];
    }

    private function ensureConfig(Device $device): DeviceConfig
    {
        return $device->config()->create(DeviceConfig::defaultsForProfile('power_saving'));
    }
}
