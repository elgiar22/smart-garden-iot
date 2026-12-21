<?php

namespace Tests\Integration;

use App\Models\Alert;
use App\Models\Device;
use App\Models\DeviceConfig;
use App\Models\TelemetryReading;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MariaDbIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function requireMariaDb(): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mariadb', 'mysql'], true)) {
            $this->markTestSkipped("Skipping native MariaDB integration test on {$driver} driver. Run via deploy/scripts/test-native-php84-mariadb.sh on the VPS.");
        }
    }

    public function test_native_php84_and_mariadb_runtime_and_schema_integrity(): void
    {
        $this->requireMariaDb();

        $this->assertTrue(version_compare(PHP_VERSION, '8.4.0', '>='), 'Expected PHP >= 8.4, got '.PHP_VERSION);

        $serverVersion = (string) DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
        $this->assertNotEmpty($serverVersion);

        $dbName = DB::connection()->getDatabaseName();
        $expectedTables = [
            'users',
            'devices',
            'device_configs',
            'telemetry_readings',
            'alerts',
            'device_diagnostics',
            'device_connection_events',
        ];

        $tables = DB::select(
            'SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = ?',
            [$dbName],
        );

        $tableMap = [];
        foreach ($tables as $t) {
            $tableMap[$t->TABLE_NAME] = $t;
        }

        foreach ($expectedTables as $name) {
            $this->assertArrayHasKey($name, $tableMap, "Missing table {$name}");
            $this->assertSame('InnoDB', $tableMap[$name]->ENGINE, "Table {$name} must use InnoDB");
            $this->assertStringStartsWith('utf8mb4', (string) $tableMap[$name]->TABLE_COLLATION, "Table {$name} must use utf8mb4");
        }

        // Verify DATETIME columns (immune to MariaDB explicit_defaults_for_timestamp auto-update quirk)
        $cols = DB::select(
            "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, EXTRA
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = ?
               AND (
                 (TABLE_NAME = 'alerts' AND COLUMN_NAME = 'triggered_at')
                 OR (TABLE_NAME = 'telemetry_readings' AND COLUMN_NAME IN ('recorded_at', 'received_at'))
               )",
            [$dbName],
        );

        $this->assertCount(3, $cols);
        foreach ($cols as $col) {
            $this->assertSame('datetime', strtolower((string) $col->DATA_TYPE), "{$col->TABLE_NAME}.{$col->COLUMN_NAME} must be DATETIME");
            $this->assertStringNotContainsStringIgnoringCase('on update', (string) $col->EXTRA);
        }
    }

    public function test_mariadb_transactions_unique_constraints_coalesce_ordering_and_alert_timestamp_stability(): void
    {
        $this->requireMariaDb();

        $admin = User::factory()->create(['role' => 'admin']);
        $device = Device::create([
            'uid' => 'esp32-mariadb-it-01',
            'name' => 'MariaDB Integration Node',
            'is_active' => true,
            'is_synthetic' => false,
            'offline_grace_sec' => 120,
        ]);
        $device->config()->create(DeviceConfig::defaultsForProfile('demo'));
        $token = $device->issueNewToken();

        // 1. Ingest a critical reading + duplicate retry under InnoDB unique index
        $t1 = CarbonImmutable::now()->subMinutes(2)->startOfSecond();
        $payload = [
            'client_reading_id' => 'mdb-unique-001',
            'recorded_at' => $t1->toIso8601String(),
            'temperature_c' => 40.2,
            'humidity_pct' => 40.0,
            'soil_raw' => 2980,
            'potentiometer_raw' => 1024,
            'notified_channels' => ['smtp'],
        ];

        $this->withToken($token)->postJson('/api/v1/telemetry', $payload)->assertStatus(201);
        $this->withToken($token)->postJson('/api/v1/telemetry', $payload)->assertOk()->assertJsonPath('status', 'duplicate');
        $this->assertSame(1, TelemetryReading::where('device_id', $device->id)->count());

        // 2. Acknowledge alert and prove triggered_at is NOT mutated by MariaDB UPDATE
        $alert = Alert::where('device_id', $device->id)->where('type', 'temp_high')->firstOrFail();
        $originalTriggeredAt = $alert->triggered_at->toIso8601String();

        $this->actingAs($admin)->postJson("/api/v1/alerts/{$alert->id}/acknowledge")->assertOk();
        $alert->refresh();
        $this->assertSame('acknowledged', $alert->status);
        $this->assertSame($originalTriggeredAt, $alert->triggered_at->toIso8601String());

        // 3. Ingest reading with NULL recorded_at (missing clock) + test COALESCE ordering & JSON breakdown
        $this->withToken($token)->postJson('/api/v1/telemetry', [
            'client_reading_id' => 'mdb-null-ts-002',
            'recorded_at' => null,
            'temperature_c' => 24.0,
            'humidity_pct' => 55.0,
            'soil_raw' => 1950,
            'potentiometer_raw' => 2048,
        ])->assertStatus(201)->assertJsonPath('timestamp_status', 'missing');

        $list = $this->actingAs($admin)->getJson("/api/v1/devices/{$device->id}/readings?range=1h")->assertOk();
        $this->assertSame(2, $list->json('count'));
        $this->assertSame('mdb-unique-001', $list->json('readings.0.client_reading_id'));
        $this->assertSame('mdb-null-ts-002', $list->json('readings.1.client_reading_id'));
        $this->assertNull($list->json('readings.1.recorded_at'));

        // 4. Deterministic latestOfMany(['received_at', 'id']) tie-breaking on MariaDB
        $sameSec = CarbonImmutable::now()->startOfSecond();
        TelemetryReading::create([
            'device_id' => $device->id,
            'client_reading_id' => 'mdb-tie-a',
            'recorded_at' => $sameSec,
            'timestamp_status' => 'verified',
            'received_at' => $sameSec,
            'temperature_c' => 22.0,
            'humidity_pct' => 50.0,
            'soil_raw' => 2000,
            'soil_pct' => 60.0,
            'health_score' => 100,
            'health_status' => 'healthy',
            'alert_level' => 'normal',
        ]);
        $second = TelemetryReading::create([
            'device_id' => $device->id,
            'client_reading_id' => 'mdb-tie-b',
            'recorded_at' => $sameSec,
            'timestamp_status' => 'verified',
            'received_at' => $sameSec,
            'temperature_c' => 23.5,
            'humidity_pct' => 52.0,
            'soil_raw' => 1980,
            'soil_pct' => 61.0,
            'health_score' => 100,
            'health_status' => 'healthy',
            'alert_level' => 'normal',
        ]);

        $device->refresh()->load('latestReading');
        $this->assertSame($second->id, $device->latestReading->id);
    }
}
