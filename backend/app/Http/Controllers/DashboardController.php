<?php

namespace App\Http\Controllers;

use App\Models\Alert;
use App\Models\Device;
use App\Services\DevicePresenceService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(
        private readonly DevicePresenceService $presenceService,
    ) {}

    public function index(Request $request): View
    {
        $devices = Device::query()
            ->with(['config', 'latestReading'])
            ->withCount(['activeAlerts', 'readings'])
            ->orderBy('name')
            ->get();

        $selectedId = (int) $request->query('device', 0);
        $selectedDevice = $devices->firstWhere('id', $selectedId) ?? $devices->first();

        return view('dashboard.index', [
            'devices' => $devices,
            'selectedDevice' => $selectedDevice,
            'hasSyntheticDemo' => $devices->contains('is_synthetic', true),
            'activeAlertCount' => Alert::query()->where('status', 'active')->count(),
            'profiles' => config('smart_garden.profiles'),
            'healthDisclaimer' => config('smart_garden.health_score.disclaimer'),
            'calibrationNotice' => config('smart_garden.soil_calibration.provisional_notice'),
            'presenceMap' => $devices->mapWithKeys(fn (Device $d) => [$d->id => $this->presenceService->evaluate($d)]),
        ]);
    }

    public function alerts(): View
    {
        $devices = Device::query()->orderBy('name')->get(['id', 'uid', 'name', 'is_synthetic']);

        return view('dashboard.alerts', [
            'devices' => $devices,
            'hasSyntheticDemo' => $devices->contains('is_synthetic', true),
            'activeAlertCount' => Alert::query()->where('status', 'active')->count(),
        ]);
    }

    public function devices(): View
    {
        $devices = Device::query()
            ->with(['config', 'latestReading'])
            ->withCount(['activeAlerts', 'readings'])
            ->orderBy('name')
            ->get();

        return view('dashboard.devices', [
            'devices' => $devices,
            'hasSyntheticDemo' => $devices->contains('is_synthetic', true),
            'activeAlertCount' => Alert::query()->where('status', 'active')->count(),
            'profiles' => config('smart_garden.profiles'),
            'calibrationNotice' => config('smart_garden.soil_calibration.provisional_notice'),
            'presenceMap' => $devices->mapWithKeys(fn (Device $d) => [$d->id => $this->presenceService->evaluate($d)]),
        ]);
    }
}
