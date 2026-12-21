<?php

namespace App\Console\Commands;

use App\Models\Alert;
use App\Models\Device;
use App\Models\DeviceConnectionEvent;
use App\Models\DeviceDiagnostic;
use App\Models\TelemetryReading;
use App\Models\User;
use Illuminate\Console\Command;

class PurgeSyntheticDataCommand extends Command
{
    protected $signature = 'garden:purge-synthetic {--keep-demo-user : Keep admin@smart-garden.local if present}';

    protected $description = 'Remove all synthetic demo devices, telemetry, alerts, diagnostics, and demo user accounts before production go-live.';

    public function handle(): int
    {
        $devicesDeleted = Device::query()->where('is_synthetic', true)->delete();
        $readingsDeleted = TelemetryReading::query()->where('is_synthetic', true)->delete();
        $alertsDeleted = Alert::query()->where('is_synthetic', true)->delete();
        $diagsDeleted = DeviceDiagnostic::query()->where('is_synthetic', true)->delete();
        $eventsDeleted = DeviceConnectionEvent::query()->where('is_synthetic', true)->delete();

        $demoUsersDeleted = 0;
        if (! $this->option('keep-demo-user')) {
            $demoUsersDeleted = User::query()->where('email', 'admin@smart-garden.local')->delete();
        }

        $this->info(sprintf(
            'Purged synthetic data: %d devices, %d readings, %d alerts, %d diagnostics, %d events, %d demo users.',
            $devicesDeleted,
            $readingsDeleted,
            $alertsDeleted,
            $diagsDeleted,
            $eventsDeleted,
            $demoUsersDeleted,
        ));

        return self::SUCCESS;
    }
}
