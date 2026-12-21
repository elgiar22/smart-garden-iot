<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Device;
use App\Models\User;
use Database\Seeders\SyntheticDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardAndManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_redirect_on_web_and_get_401_json_on_api(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->getJson('/api/v1/devices')->assertStatus(401);
        $this->get('/login')->assertOk();
    }

    public function test_admin_can_register_device_configure_profiles_and_rotate_tokens(): void
    {
        $user = User::factory()->create(['role' => 'admin']);

        $create = $this->actingAs($user)->postJson('/api/v1/devices', [
            'uid' => 'esp32-herb-box',
            'name' => 'Kitchen Herb Box',
            'location' => 'Window Sill',
            'operating_profile' => 'demo',
        ]);

        $create->assertStatus(201)
            ->assertJsonPath('device.uid', 'esp32-herb-box')
            ->assertJsonPath('device.operating_profile', 'demo')
            ->assertJsonPath('device.soil_calibration_verified', false);

        $plainToken = $create->json('api_token');
        $deviceId = $create->json('device.id');
        $this->assertStringStartsWith('sg_', $plainToken);

        // Plaintext token is NOT stored in DB
        $device = Device::findOrFail($deviceId);
        $this->assertSame(hash('sha256', $plainToken), $device->api_token_hash);

        // Update remote config with approved Demo intervals (60 / 30 / 15) + verify calibration
        $this->actingAs($user)->putJson("/api/v1/devices/{$deviceId}/config", [
            'operating_profile' => 'demo',
            'sleep_normal_sec' => 60,
            'sleep_warning_sec' => 30,
            'sleep_critical_sec' => 15,
            'soil_dry_raw' => 3150,
            'soil_wet_raw' => 1180,
            'soil_calibration_verified' => true,
            'soil_calibration_notes' => 'Bench verified in dry air and water cup',
            'weight_soil' => 50,
            'weight_temp' => 30,
            'weight_humidity' => 20,
        ])->assertOk()
            ->assertJsonPath('config.version', 2)
            ->assertJsonPath('config.soil_calibration_verified', true)
            ->assertJsonPath('device_payload.sleep.critical_sec', 15);

        // Rejects below-minimum sleep (< 15s) and invalid weight sums
        $this->actingAs($user)->putJson("/api/v1/devices/{$deviceId}/config", [
            'sleep_critical_sec' => 5,
            'weight_soil' => 70,
            'weight_temp' => 30,
            'weight_humidity' => 20,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['sleep_critical_sec', 'weight_soil']);

        // Rotate token invalidates previous token
        $rotate = $this->actingAs($user)->postJson("/api/v1/devices/{$deviceId}/token/rotate")->assertOk();
        $newToken = $rotate->json('api_token');
        $this->assertNotSame($plainToken, $newToken);

        $this->withToken($plainToken)->getJson('/api/v1/device/config')->assertStatus(401);
        $this->withToken($newToken)->getJson('/api/v1/device/config')->assertOk();
    }

    public function test_synthetic_demo_dashboard_renders_charts_csv_and_alert_actions(): void
    {
        $this->seed(SyntheticDemoSeeder::class);
        $user = User::where('email', 'admin@smart-garden.local')->firstOrFail();

        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertSee('Synthetic Demo Data')
            ->assertSee('Provisional Calibration')
            ->assertSee('Plant Health Score');

        $this->actingAs($user)->get('/alerts')->assertOk()->assertSee('Alert Center');
        $this->actingAs($user)->get('/devices')->assertOk()->assertSee('Demo Mode');

        $greenhouse = Device::where('uid', 'esp32-garden-greenhouse')->firstOrFail();

        $this->actingAs($user)
            ->getJson("/api/v1/devices/{$greenhouse->id}/readings?range=24h")
            ->assertOk()
            ->assertJsonPath('soil_calibration_verified', false);

        $csvResponse = $this->actingAs($user)
            ->get("/api/v1/devices/{$greenhouse->id}/readings/export.csv?range=24h");
        $csvResponse->assertOk();
        $csvContent = $csvResponse->streamedContent();
        $this->assertStringContainsString('client_reading_id,recorded_at_utc,received_at_utc,timestamp_status', $csvContent);
        $this->assertStringContainsString('esp32-garden-greenhouse', $csvContent);

        $alert = Alert::where('status', 'active')->firstOrFail();
        $this->actingAs($user)
            ->postJson("/api/v1/alerts/{$alert->id}/acknowledge")
            ->assertOk()
            ->assertJsonPath('alert.status', 'acknowledged');

        $this->actingAs($user)
            ->postJson("/api/v1/alerts/{$alert->id}/resolve")
            ->assertOk()
            ->assertJsonPath('alert.status', 'resolved');
    }
}
