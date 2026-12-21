<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SyntheticDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use RuntimeException;
use Tests\TestCase;

class ProductionReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_never_exposes_demo_credentials(): void
    {
        $this->seed(SyntheticDemoSeeder::class);

        $response = $this->get('/login');
        $response->assertOk()
            ->assertDontSee('SmartGardenDemo2026!')
            ->assertDontSee('Local Synthetic Demo Acceptance Account')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_default_database_seeder_does_not_create_demo_credentials(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, User::count());
        $this->assertSame(0, Device::count());
    }

    public function test_synthetic_demo_seeder_refuses_to_run_in_production(): void
    {
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $this->expectException(RuntimeException::class);
            app(SyntheticDemoSeeder::class)->run();
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_create_admin_and_purge_synthetic_commands_work_safely(): void
    {
        $this->seed(SyntheticDemoSeeder::class);

        // Create a real production device & admin
        Device::create([
            'uid' => 'esp32-real-node-01',
            'name' => 'Real Greenhouse Sensor',
            'is_active' => true,
            'is_synthetic' => false,
        ]);

        // Weak password rejected
        $this->artisan('garden:create-admin', [
            '--name' => 'Ops Admin',
            '--email' => 'ops@garden.example',
            '--password' => 'short',
        ])->assertFailed();

        // Strong password accepted
        $this->artisan('garden:create-admin', [
            '--name' => 'Ops Admin',
            '--email' => 'ops@garden.example',
            '--password' => 'StrongProdPass#2026!',
        ])->assertSuccessful();

        // Purge removes synthetic data & demo user, preserving real admin & real device
        $this->artisan('garden:purge-synthetic')->assertSuccessful();

        $this->assertDatabaseMissing('users', ['email' => 'admin@smart-garden.local']);
        $this->assertDatabaseHas('users', ['email' => 'ops@garden.example', 'role' => 'admin']);
        $this->assertSame(0, Device::where('is_synthetic', true)->count());
        $this->assertDatabaseHas('devices', ['uid' => 'esp32-real-node-01', 'is_synthetic' => false]);
    }

    public function test_preflight_fails_when_non_production_or_demo_data_present(): void
    {
        $this->seed(SyntheticDemoSeeder::class);

        $this->artisan('garden:preflight')
            ->expectsOutputToContain('Preflight FAILED')
            ->assertFailed();
    }

    public function test_production_https_enforcement_redirects_web_and_supports_trusted_proxy(): void
    {
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';
        config(['smart_garden.security.require_https_in_production' => true]);

        try {
            // Internal container loopback healthcheck (/up from 127.0.0.1) succeeds
            $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
                ->get('http://127.0.0.1/up')
                ->assertOk();

            // Direct loopback probe without forwarded headers succeeds
            $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.2'])
                ->get('http://127.0.0.1:8000/up')
                ->assertOk();

            // Proxied plain HTTP /up (with X-Forwarded-For, no HTTPS) still redirects 301
            $this->withServerVariables([
                'REMOTE_ADDR' => '127.0.0.2',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.10',
            ])->get('http://localhost/up')
                ->assertStatus(301);

            // External plain HTTP /up (public IP) still redirects 301 to HTTPS
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
                ->get('http://localhost/up')
                ->assertStatus(301);

            // Plain HTTP web request redirects 301 to HTTPS
            $this->get('http://localhost/login')
                ->assertStatus(301)
                ->assertRedirect('https://localhost/login');

            // Behind configured trusted local proxy (Nginx SSL termination), X-Forwarded-Proto: https succeeds with HSTS
            TrustProxies::at(['127.0.0.1', '127.0.0.2']);
            $this->withServerVariables([
                'REMOTE_ADDR' => '127.0.0.2',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.10',
                'HTTP_X_FORWARDED_PROTO' => 'https',
                'HTTP_X_FORWARDED_HOST' => 'garden.example',
            ])->get('/login')
                ->assertOk()
                ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains')
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('X-Frame-Options', 'DENY');
        } finally {
            TrustProxies::at([]);
            $this->app['env'] = $originalEnv;
        }
    }
}
