<?php

namespace App\Console\Commands;

use App\Models\Alert;
use App\Models\Device;
use App\Models\TelemetryReading;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class DeploymentPreflightCommand extends Command
{
    protected $signature = 'garden:preflight';

    protected $description = 'Verify PHP 8.4, MariaDB, HTTPS, authentication, built assets, and zero demo data before production deployment.';

    public function handle(): int
    {
        $failures = [];
        $pass = fn (string $label, string $detail) => $this->line("  [PASS] {$label}: {$detail}");
        $fail = function (string $label, string $detail) use (&$failures): void {
            $failures[] = "{$label}: {$detail}";
            $this->error("  [FAIL] {$label}: {$detail}");
        };

        $this->info('Smart Garden IoT — Production Deployment Preflight');

        // 1. PHP Runtime >= 8.4
        if (version_compare(PHP_VERSION, '8.4.0', '>=')) {
            $pass('PHP Runtime', PHP_VERSION);
        } else {
            $fail('PHP Runtime', 'Found '.PHP_VERSION.', require PHP >= 8.4.0');
        }

        // 2. Required Extensions
        $requiredExt = ['pdo_mysql', 'mbstring', 'openssl', 'curl', 'bcmath', 'intl', 'xml'];
        $missingExt = array_values(array_filter($requiredExt, fn (string $ext) => ! extension_loaded($ext)));
        if ($missingExt === []) {
            $pass('PHP Extensions', implode(', ', $requiredExt));
        } else {
            $fail('PHP Extensions', 'Missing: '.implode(', ', $missingExt));
        }

        // 3. Production Environment & Debug Flags
        if (app()->isProduction()) {
            $pass('APP_ENV', 'production');
        } else {
            $fail('APP_ENV', 'Currently "'.app()->environment().'" (must be "production")');
        }

        if (! config('app.debug')) {
            $pass('APP_DEBUG', 'false');
        } else {
            $fail('APP_DEBUG', 'Must be false in production');
        }

        if (filled(config('app.key'))) {
            $pass('APP_KEY', 'configured');
        } else {
            $fail('APP_KEY', 'Missing APP_KEY (run php artisan key:generate)');
        }

        // 4. HTTPS & Session Cookie Security
        $appUrl = (string) config('app.url', '');
        if (str_starts_with($appUrl, 'https://')) {
            $pass('APP_URL', $appUrl);
        } else {
            $fail('APP_URL', 'Must start with https:// (currently "'.$appUrl.'")');
        }

        if ((bool) config('smart_garden.security.require_https_in_production', false)) {
            $pass('SMART_GARDEN_FORCE_HTTPS', 'enabled');
        } else {
            $fail('SMART_GARDEN_FORCE_HTTPS', 'Must be true in production');
        }

        if ((bool) config('session.secure', false)) {
            $pass('SESSION_SECURE_COOKIE', 'true');
        } else {
            $fail('SESSION_SECURE_COOKIE', 'Must be true for HTTPS production sessions');
        }

        // 5. Database Connectivity & MariaDB Check
        $driver = (string) config('database.default');
        try {
            DB::connection()->getPdo();
            $version = DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
            if (in_array($driver, ['mariadb', 'mysql'], true)) {
                $pass('Database', "{$driver} ({$version})");
            } else {
                $fail('Database', "Driver is \"{$driver}\"; production target should be mariadb");
            }
        } catch (Throwable $e) {
            $fail('Database', 'Connection failed: '.$e->getMessage());
        }

        // 6. Built Frontend Assets
        $manifestPath = public_path('build/manifest.json');
        if (is_file($manifestPath)) {
            $pass('Frontend Assets', 'public/build/manifest.json present');
        } else {
            $fail('Frontend Assets', 'Missing public/build/manifest.json (run npm run build)');
        }

        // 7. Zero Synthetic Data & Zero Demo Credentials
        try {
            $syntheticCount = Device::query()->where('is_synthetic', true)->count()
                + TelemetryReading::query()->where('is_synthetic', true)->count()
                + Alert::query()->where('is_synthetic', true)->count();

            if ($syntheticCount === 0) {
                $pass('Synthetic Data', '0 synthetic records present');
            } else {
                $fail('Synthetic Data', "{$syntheticCount} synthetic records found (run php artisan garden:purge-synthetic)");
            }

            $demoUserExists = User::query()->where('email', 'admin@smart-garden.local')->exists();
            if (! $demoUserExists) {
                $pass('Demo Credentials', 'No admin@smart-garden.local demo account present');
            } else {
                $fail('Demo Credentials', 'Demo account admin@smart-garden.local still exists (run php artisan garden:purge-synthetic)');
            }

            $realAdmins = User::query()->where('role', 'admin')->where('email', '!=', 'admin@smart-garden.local')->count();
            if ($realAdmins >= 1) {
                $pass('Admin Accounts', "{$realAdmins} production administrator account(s) provisioned");
            } else {
                $fail('Admin Accounts', 'No production admin user found (run php artisan garden:create-admin)');
            }
        } catch (Throwable $e) {
            $fail('Schema / Accounts Check', 'Could not query application tables (run php artisan migrate --force): '.$e->getMessage());
        }

        if ($failures !== []) {
            $this->newLine();
            $this->error('Preflight FAILED with '.count($failures).' issue(s). Resolve before going live.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Preflight PASSED — Ready for production deployment.');

        return self::SUCCESS;
    }
}
