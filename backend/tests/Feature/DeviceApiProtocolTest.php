<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Device;
use App\Models\DeviceConfig;
use App\Models\TelemetryReading;
use App\Services\DevicePresenceService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeviceApiProtocolTest extends TestCase
{
    use RefreshDatabase;

    private function provisionDevice(string $profile = 'demo'): array
    {
        $device = Device::create([
            'uid' => 'esp32-test-'.uniqid(),
            'name' => 'Test ESP32 Node',
            'location' => 'Lab Bench',
            'is_active' => true,
            'offline_grace_sec' => 120,
        ]);
        $defaults = DeviceConfig::defaultsForProfile($profile);
        $device->config()->create($defaults);
        $device->forceFill(['expected_sleep_sec' => $defaults['sleep_normal_sec']])->save();
        $token = $device->issueNewToken();

        return [$device->fresh('config'), $token];
    }

    public function test_device_token_authentication_and_revocation(): void
    {
        [$device, $token] = $this->provisionDevice('demo');

        $this->getJson('/api/v1/device/config')->assertStatus(401);
        $this->withToken('sg_invalid_token_value_12345')->getJson('/api/v1/device/config')->assertStatus(401);

        $res = $this->withToken($token)->getJson('/api/v1/device/config');
        $res->assertOk()
            ->assertJsonPath('operating_profile', 'demo')
            ->assertJsonPath('sleep.normal_sec', 60)
            ->assertJsonPath('sleep.warning_sec', 30)
            ->assertJsonPath('sleep.critical_sec', 15)
            ->assertJsonPath('soil_calibration.provisional', true)
            ->assertJsonPath('tls_policy.verified_tls_required', true)
            ->assertJsonPath('tls_policy.allow_insecure_fallback_in_production', false);

        // ETag / version matching returns 304 Not Modified
        $this->withToken($token)
            ->get('/api/v1/device/config?version=1', ['Accept' => 'application/json'])
            ->assertStatus(304);

        // Revoking token immediately blocks access
        $device->revokeToken();
        $this->withToken($token)->getJson('/api/v1/device/config')->assertStatus(401);
    }

    public function test_production_mode_enforces_https_on_api(): void
    {
        [, $token] = $this->provisionDevice('power_saving');

        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';
        config(['smart_garden.security.require_https_in_production' => true]);

        try {
            $this->withToken($token)
                ->getJson('http://localhost/api/v1/device/config')
                ->assertStatus(426)
                ->assertJsonPath('error', 'https_required');

            $this->withToken($token)
                ->getJson('https://localhost/api/v1/device/config')
                ->assertOk()
                ->assertHeader('Strict-Transport-Security');
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_telemetry_idempotency_and_alert_deduplication_with_edge_channels(): void
    {
        [$device, $token] = $this->provisionDevice('demo');

        $payload = [
            'client_reading_id' => 'esp32-nonceA-0001',
            'recorded_at' => now()->subSeconds(5)->toIso8601String(),
            'temperature_c' => 39.5,
            'humidity_pct' => 45.0,
            'soil_raw' => 2950,
            'potentiometer_raw' => 1500,
            'config_version_used' => 1,
            'wifi_rssi' => -62,
            'notified_channels' => ['smtp', 'telegram'],
        ];

        $this->withToken($token)
            ->postJson('/api/v1/telemetry', $payload)
            ->assertStatus(201)
            ->assertJsonPath('status', 'created')
            ->assertJsonPath('alert_level', 'critical')
            ->assertJsonPath('recommended_sleep_sec', 15);

        // Duplicate client_reading_id is acknowledged idempotently without inserting a second row
        $this->withToken($token)
            ->postJson('/api/v1/telemetry', $payload)
            ->assertOk()
            ->assertJsonPath('status', 'duplicate')
            ->assertJsonPath('acknowledged', true);

        $this->assertSame(1, TelemetryReading::where('device_id', $device->id)->count());

        // Second fresh reading with same critical condition merges channels instead of duplicating alert rows
        $payload2 = array_merge($payload, [
            'client_reading_id' => 'esp32-nonceA-0002',
            'recorded_at' => now()->toIso8601String(),
            'notified_channels' => ['ntfy'],
        ]);

        $this->withToken($token)->postJson('/api/v1/telemetry', $payload2)->assertStatus(201);

        $tempAlert = Alert::where('device_id', $device->id)->where('type', 'temp_high')->first();
        $this->assertNotNull($tempAlert);
        $this->assertSame(1, Alert::where('device_id', $device->id)->where('type', 'temp_high')->count());
        $this->assertSame(2, $tempAlert->occurrence_count);
        $this->assertEqualsCanonicalizing(['smtp', 'telegram', 'ntfy'], $tempAlert->notified_channels);
    }

    public function test_missing_and_unreliable_timestamps_are_never_fabricated(): void
    {
        [$device, $token] = $this->provisionDevice('demo');

        $this->withToken($token)->postJson('/api/v1/telemetry', [
            'client_reading_id' => 'missing-ts-001',
            'recorded_at' => null,
            'temperature_c' => 24.0,
            'humidity_pct' => 55.0,
            'soil_raw' => 2000,
        ])->assertStatus(201)
            ->assertJsonPath('timestamp_status', 'missing');

        $this->withToken($token)->postJson('/api/v1/telemetry', [
            'client_reading_id' => 'epoch-1970-002',
            'recorded_at' => 120,
            'temperature_c' => 24.0,
            'humidity_pct' => 55.0,
            'soil_raw' => 2000,
        ])->assertStatus(201)
            ->assertJsonPath('timestamp_status', 'unreliable');

        $r1 = TelemetryReading::where('client_reading_id', 'missing-ts-001')->first();
        $r2 = TelemetryReading::where('client_reading_id', 'epoch-1970-002')->first();

        $this->assertNull($r1->recorded_at);
        $this->assertSame('missing', $r1->timestamp_status);
        $this->assertNull($r2->recorded_at);
        $this->assertSame('unreliable', $r2->timestamp_status);
        $this->assertSame('120', $r2->raw_device_timestamp);
    }

    public function test_batch_sync_returns_explicit_per_item_acks_and_isolates_stale_buffered_alerts(): void
    {
        [$device, $token] = $this->provisionDevice('power_saving');

        // First send a fresh healthy live reading
        $liveTime = now()->subSeconds(10);
        $this->withToken($token)->postJson('/api/v1/telemetry', [
            'client_reading_id' => 'live-current-001',
            'recorded_at' => $liveTime->toIso8601String(),
            'temperature_c' => 23.0,
            'humidity_pct' => 55.0,
            'soil_raw' => 1950,
            'sleep_sec_applied' => 900,
        ])->assertStatus(201);

        $this->assertSame(0, Alert::where('device_id', $device->id)->count());

        // Now sync an offline batch containing:
        // 1) An old buffered CRITICAL reading (2 hours ago) -> must NOT open active alerts or rewind last_reading_at!
        // 2) A duplicate of live-current-001 -> must be acknowledged as duplicate
        // 3) An invalid item (soil_raw out of range 99999) -> must be rejected and NOT in acknowledged_ids!
        $batchRes = $this->withToken($token)->postJson('/api/v1/telemetry/batch', [
            'readings' => [
                [
                    'client_reading_id' => 'buffered-old-crit-001',
                    'recorded_at' => now()->subHours(2)->toIso8601String(),
                    'is_buffered' => true,
                    'temperature_c' => 42.0,
                    'humidity_pct' => 15.0,
                    'soil_raw' => 3100,
                    'sleep_sec_applied' => 120,
                ],
                [
                    'client_reading_id' => 'live-current-001',
                    'recorded_at' => $liveTime->toIso8601String(),
                    'is_buffered' => true,
                    'temperature_c' => 23.0,
                    'humidity_pct' => 55.0,
                    'soil_raw' => 1950,
                ],
                [
                    'client_reading_id' => 'corrupt-item-003',
                    'recorded_at' => now()->subHour()->toIso8601String(),
                    'soil_raw' => 99999,
                ],
            ],
        ]);

        $batchRes->assertOk()
            ->assertJsonPath('status', 'partial')
            ->assertJsonPath('accepted_count', 1)
            ->assertJsonPath('duplicate_count', 1)
            ->assertJsonPath('rejected_count', 1);

        $acks = $batchRes->json('acknowledged_ids');
        $this->assertContains('buffered-old-crit-001', $acks);
        $this->assertContains('live-current-001', $acks);
        $this->assertNotContains('corrupt-item-003', $acks);

        // Stale buffered critical reading did NOT trigger current active alerts
        $this->assertSame(0, Alert::where('device_id', $device->id)->where('status', 'active')->count());

        // Device presence & sleep expectation were NOT corrupted by the older buffered reading
        $device->refresh();
        $this->assertSame('normal', $device->last_sleep_mode);
        $this->assertSame(900, $device->expected_sleep_sec);
        $this->assertTrue($device->last_reading_at->greaterThanOrEqualTo($liveTime->subSecond()));
    }

    public function test_sleep_aware_presence_and_offline_detection(): void
    {
        [$device, $token] = $this->provisionDevice('power_saving');
        $presence = app(DevicePresenceService::class);

        // Device enters 900s deep sleep
        $this->withToken($token)->postJson('/api/v1/device/heartbeat', [
            'state' => 'sleeping',
            'sleep_mode' => 'normal',
            'expected_sleep_sec' => 900,
            'wifi_rssi' => -64,
        ])->assertOk();

        $device->refresh();

        // 10 minutes later (600s <= 900s + 120s grace): MUST be sleeping, NOT offline!
        $duringSleep = $presence->evaluate($device, CarbonImmutable::now()->addSeconds(600));
        $this->assertSame('sleeping', $duringSleep['status']);
        $this->assertFalse($duringSleep['is_overdue']);

        // 20 minutes later (1200s > 900s + 120s grace): MUST be offline and open alert!
        $overdueTime = CarbonImmutable::now()->addSeconds(1200);
        $afterGrace = $presence->evaluate($device, $overdueTime);
        $this->assertSame('offline', $afterGrace['status']);
        $this->assertTrue($afterGrace['is_overdue']);

        $created = $presence->detectOfflineDevices($overdueTime);
        $this->assertSame(1, $created);
        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->id,
            'type' => 'device_offline',
            'status' => 'active',
        ]);

        // Device wakes up and checks in -> offline alert auto-resolves
        $this->withToken($token)->postJson('/api/v1/device/heartbeat', [
            'state' => 'online',
            'wifi_rssi' => -61,
        ])->assertOk();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->id,
            'type' => 'device_offline',
            'status' => 'resolved',
        ]);
    }
}
