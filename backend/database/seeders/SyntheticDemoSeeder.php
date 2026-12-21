<?php

namespace Database\Seeders;

use App\Models\Alert;
use App\Models\Device;
use App\Models\DeviceConfig;
use App\Models\DeviceConnectionEvent;
use App\Models\DeviceDiagnostic;
use App\Models\TelemetryReading;
use App\Models\User;
use App\Services\AlertEvaluator;
use App\Services\DevicePresenceService;
use App\Services\PlantHealthCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

class SyntheticDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('SyntheticDemoSeeder is disabled in production environments.');
        }

        $generatedPassword = Str::password(20);
        $demoPassword = env('LOCAL_DEMO_ADMIN_PASSWORD') ?: $generatedPassword;

        User::query()->updateOrCreate(
            ['email' => 'admin@smart-garden.local'],
            [
                'name' => 'Garden Admin (Local Demo)',
                'password' => $demoPassword,
                'role' => 'admin',
            ],
        );

        if ($this->command !== null) {
            $this->command->warn('Seeded LOCAL-ONLY synthetic demo data (never use in production).');
            $this->command->line('Local Demo Email: admin@smart-garden.local');
            if (! env('LOCAL_DEMO_ADMIN_PASSWORD')) {
                $this->command->line('Generated Local Demo Password: '.$generatedPassword);
            }
        }

        $calculator = app(PlantHealthCalculator::class);
        $alertEvaluator = app(AlertEvaluator::class);
        $presenceService = app(DevicePresenceService::class);
        $now = CarbonImmutable::now();

        // 1. Online node in Demo Mode (60 / 30 / 15s)
        $greenhouse = $this->seedDevice(
            uid: 'esp32-garden-greenhouse',
            name: 'Greenhouse Herb Bed [Synthetic]',
            location: 'Glasshouse Bay 1',
            profile: 'demo',
            firmwareVersion: '1.2.0-sim',
            lastSeenAt: $now->subSeconds(22),
            lastReportedState: 'online',
            lastSleepMode: 'normal',
            expectedSleepSec: 60,
            lastRssi: -58,
            now: $now,
        );
        $this->seedSeries(
            device: $greenhouse,
            calculator: $calculator,
            alertEvaluator: $alertEvaluator,
            now: $now,
            count: 48,
            stepMinutes: 30,
            baseTemp: 23.5,
            tempAmp: 3.2,
            baseHum: 58.0,
            humAmp: 7.5,
            startSoilRaw: 1900,
            endSoilRaw: 2050,
            basePot: 2150,
            includeBufferedSample: true,
            includeMissingTimestampSample: true,
        );

        // 2. Sleeping node in Power Saving Mode (900 / 300 / 120s) with active soil_dry & temp_high warnings
        $terrace = $this->seedDevice(
            uid: 'esp32-garden-terrace',
            name: 'South Terrace Planter [Synthetic]',
            location: 'Outdoor Terrace South',
            profile: 'power_saving',
            firmwareVersion: '1.2.0-sim',
            lastSeenAt: $now->subMinutes(3),
            lastReportedState: 'sleeping',
            lastSleepMode: 'warning',
            expectedSleepSec: 300,
            lastRssi: -69,
            now: $now,
        );
        $this->seedSeries(
            device: $terrace,
            calculator: $calculator,
            alertEvaluator: $alertEvaluator,
            now: $now->subMinutes(3),
            count: 36,
            stepMinutes: 40,
            baseTemp: 30.2,
            tempAmp: 4.5,
            baseHum: 34.0,
            humAmp: 5.5,
            startSoilRaw: 2350,
            endSoilRaw: 2740,
            basePot: 1420,
            includeBufferedSample: false,
            includeMissingTimestampSample: false,
            overrideLatest: ['temp' => 34.4, 'hum' => 29.0, 'soil_raw' => 2740, 'pot' => 1480],
        );

        DeviceDiagnostic::query()->firstOrCreate(
            ['device_id' => $terrace->id, 'code' => 'WIFI_RECONNECT_RETRY'],
            [
                'level' => 'warning',
                'message' => 'Synthetic diagnostic: Wi-Fi required 2 attempts before TLS handshake succeeded.',
                'context' => ['attempts' => 2, 'rssi' => -69, 'synthetic' => true],
                'occurred_at' => $now->subHours(2),
                'timestamp_status' => 'verified',
                'received_at' => $now->subHours(2)->addSeconds(4),
                'is_synthetic' => true,
            ],
        );

        // 3. Offline node in Power Saving Mode (missed expected wake window)
        $orchard = $this->seedDevice(
            uid: 'esp32-garden-orchard',
            name: 'Orchard Drip Node [Synthetic]',
            location: 'West Citrus Row',
            profile: 'power_saving',
            firmwareVersion: '1.1.8-sim',
            lastSeenAt: $now->subHours(3),
            lastReportedState: 'sleeping',
            lastSleepMode: 'normal',
            expectedSleepSec: 900,
            lastRssi: -78,
            now: $now,
        );
        $this->seedSeries(
            device: $orchard,
            calculator: $calculator,
            alertEvaluator: $alertEvaluator,
            now: $now->subHours(3),
            count: 24,
            stepMinutes: 60,
            baseTemp: 21.0,
            tempAmp: 3.8,
            baseHum: 62.0,
            humAmp: 8.0,
            startSoilRaw: 1750,
            endSoilRaw: 1920,
            basePot: 3100,
            includeBufferedSample: false,
            includeMissingTimestampSample: false,
        );

        // Trigger sleep-aware offline detection so the overdue orchard node opens a real device_offline alert
        $presenceService->detectOfflineDevices($now);
    }

    private function seedDevice(
        string $uid,
        string $name,
        string $location,
        string $profile,
        string $firmwareVersion,
        CarbonImmutable $lastSeenAt,
        string $lastReportedState,
        string $lastSleepMode,
        int $expectedSleepSec,
        int $lastRssi,
        CarbonImmutable $now,
    ): Device {
        $device = Device::query()->firstOrNew(['uid' => $uid]);
        $isNew = ! $device->exists;

        $device->fill([
            'name' => $name,
            'location' => $location,
            'notes' => 'Synthetic demo device seeded for local acceptance testing. Not connected to physical ESP32 hardware.',
            'firmware_version' => $firmwareVersion,
            'is_active' => true,
            'is_synthetic' => true,
            'last_seen_at' => $lastSeenAt,
            'last_sync_at' => $lastSeenAt,
            'last_reading_at' => $lastSeenAt,
            'last_reported_state' => $lastReportedState,
            'last_sleep_mode' => $lastSleepMode,
            'expected_sleep_sec' => $expectedSleepSec,
            'offline_grace_sec' => 120,
            'last_rssi' => $lastRssi,
            'last_ip' => '127.0.0.1',
        ])->save();

        if ($isNew || $device->api_token_hash === null) {
            $device->issueNewToken();
        }

        if ($device->config === null) {
            $device->config()->create(DeviceConfig::defaultsForProfile($profile));
        }

        DeviceConnectionEvent::query()->firstOrCreate(
            ['device_id' => $device->id, 'event_type' => $lastReportedState === 'sleeping' ? 'entering_sleep' : 'telemetry_sync'],
            [
                'sleep_mode' => $lastSleepMode,
                'sleep_sec' => $expectedSleepSec,
                'wifi_rssi' => $lastRssi,
                'buffered_count' => 0,
                'ip_address' => '127.0.0.1',
                'details' => ['synthetic' => true],
                'is_synthetic' => true,
                'occurred_at' => $lastSeenAt,
            ],
        );

        return $device->load('config');
    }

    /**
     * @param  array{temp: float, hum: float, soil_raw: int, pot: int}|null  $overrideLatest
     */
    private function seedSeries(
        Device $device,
        PlantHealthCalculator $calculator,
        AlertEvaluator $alertEvaluator,
        CarbonImmutable $now,
        int $count,
        int $stepMinutes,
        float $baseTemp,
        float $tempAmp,
        float $baseHum,
        float $humAmp,
        int $startSoilRaw,
        int $endSoilRaw,
        int $basePot,
        bool $includeBufferedSample,
        bool $includeMissingTimestampSample,
        ?array $overrideLatest = null,
    ): void {
        if ($device->readings()->exists()) {
            return;
        }

        $config = $device->config;
        $latestReading = null;
        $latestEval = null;

        for ($i = $count - 1; $i >= 0; $i--) {
            $ts = $now->subMinutes($i * $stepMinutes);
            $phase = (($count - $i) / max(1, $count)) * M_PI * 2;
            $progress = ($count - 1 - $i) / max(1, $count - 1);

            $temp = round($baseTemp + sin($phase) * $tempAmp, 1);
            $hum = round(max(15.0, min(95.0, $baseHum - sin($phase) * $humAmp)), 1);
            $soilRaw = (int) round($startSoilRaw + ($endSoilRaw - $startSoilRaw) * $progress + cos($phase * 2) * 35);
            $pot = (int) max(0, min(4095, round($basePot + sin($phase * 1.5) * 280)));

            if ($i === 0 && $overrideLatest !== null) {
                $temp = $overrideLatest['temp'];
                $hum = $overrideLatest['hum'];
                $soilRaw = $overrideLatest['soil_raw'];
                $pot = $overrideLatest['pot'];
            }

            $isBuffered = $includeBufferedSample && in_array($i, [8, 7, 6], true);
            $missingClock = $includeMissingTimestampSample && $i === 12;

            $health = $calculator->evaluate($temp, $hum, $soilRaw, $config, 0);
            $alertEval = $alertEvaluator->evaluate($temp, $hum, $soilRaw, $health['soil_pct'], $config, 0);

            $reading = TelemetryReading::create([
                'device_id' => $device->id,
                'client_reading_id' => sprintf('syn-%s-%04d', $device->uid, $count - $i),
                'recorded_at' => $missingClock ? null : $ts,
                'raw_device_timestamp' => $missingClock ? null : $ts->toIso8601String(),
                'timestamp_status' => $missingClock ? 'missing' : 'verified',
                'received_at' => $isBuffered ? $ts->addMinutes(45) : $ts->addSeconds(2),
                'is_buffered' => $isBuffered,
                'is_stale' => $isBuffered,
                'is_synthetic' => true,
                'temperature_c' => $temp,
                'humidity_pct' => $hum,
                'soil_raw' => $soilRaw,
                'soil_pct' => $health['soil_pct'],
                'potentiometer_raw' => $pot,
                'health_score' => $health['health_score'],
                'health_status' => $health['health_status'],
                'health_summary' => $health['health_summary'],
                'health_breakdown' => $health['health_breakdown'],
                'alert_level' => $alertEval['alert_level'],
                'sensor_fault_flags' => $alertEval['computed_fault_flags'],
                'config_version_used' => $config->version,
                'wifi_rssi' => $device->last_rssi,
                'sleep_sec_applied' => $alertEval['recommended_sleep_sec'],
            ]);

            if ($i === 0) {
                $latestReading = $reading;
                $latestEval = $alertEval;
            }
        }

        if ($includeBufferedSample) {
            DeviceConnectionEvent::create([
                'device_id' => $device->id,
                'event_type' => 'batch_sync',
                'sleep_mode' => 'normal',
                'sleep_sec' => $config->sleep_normal_sec,
                'wifi_rssi' => $device->last_rssi,
                'buffered_count' => 3,
                'ip_address' => '127.0.0.1',
                'details' => ['accepted' => 3, 'duplicates' => 0, 'rejected' => 0, 'synthetic' => true],
                'is_synthetic' => true,
                'occurred_at' => $now->subHours(3),
            ]);
        }

        if ($latestReading !== null && $latestEval !== null) {
            $channels = $latestEval['alert_level'] !== 'normal' ? ['smtp', 'telegram', 'ntfy'] : [];
            $alertEvaluator->syncActiveAlerts($device, $latestReading, $latestEval, $now, $channels);
        }

        // Seed one historical resolved alert on terrace for Alert Center demonstration
        if ($device->uid === 'esp32-garden-terrace') {
            Alert::create([
                'device_id' => $device->id,
                'type' => 'humidity_low',
                'severity' => 'warning',
                'status' => 'resolved',
                'source' => 'backend',
                'fingerprint' => 'threshold:humidity_low',
                'title' => 'Low Humidity Warning',
                'message' => 'Synthetic historical alert: Humidity dipped briefly to 27.5% before recovering.',
                'metric_value' => 27.5,
                'notified_channels' => ['ntfy'],
                'is_synthetic' => true,
                'triggered_at' => $now->subHours(9),
                'last_seen_at' => $now->subHours(8),
                'occurrence_count' => 2,
                'resolved_at' => $now->subHours(7),
            ]);
        }
    }
}
