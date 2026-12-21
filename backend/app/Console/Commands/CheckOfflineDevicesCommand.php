<?php

namespace App\Console\Commands;

use App\Services\DevicePresenceService;
use Illuminate\Console\Command;

class CheckOfflineDevicesCommand extends Command
{
    protected $signature = 'garden:check-offline';

    protected $description = 'Detect active Smart Garden devices that missed their expected wake window and open deduplicated offline alerts.';

    public function handle(DevicePresenceService $presenceService): int
    {
        $created = $presenceService->detectOfflineDevices();

        $this->info("Offline check complete. Newly opened offline alerts: {$created}");

        return self::SUCCESS;
    }
}
