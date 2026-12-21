<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDeviceRequest;
use App\Http\Requests\UpdateDeviceConfigRequest;
use App\Http\Requests\UpdateDeviceRequest;
use App\Models\Device;
use App\Models\DeviceConfig;
use App\Models\DeviceConnectionEvent;
use App\Models\TelemetryReading;
use App\Services\DevicePresenceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DeviceManagementController extends Controller
{
    public function __construct(
        private readonly DevicePresenceService $presenceService,
    ) {}

    public function index(): JsonResponse
    {
        $devices = Device::query()
            ->with(['config', 'latestReading'])
            ->withCount(['activeAlerts', 'readings'])
            ->orderBy('name')
            ->get()
            ->map(fn (Device $device) => $this->serializeDevice($device));

        return response()->json([
            'devices' => $devices,
            'profiles' => config('smart_garden.profiles'),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function store(StoreDeviceRequest $request): JsonResponse
    {
        $data = $request->validated();
        $profile = $data['operating_profile'] ?? 'power_saving';

        [$device, $plainToken] = DB::transaction(function () use ($data, $profile): array {
            $device = Device::create([
                'uid' => $data['uid'],
                'name' => $data['name'],
                'location' => $data['location'] ?? null,
                'notes' => $data['notes'] ?? null,
                'firmware_version' => $data['firmware_version'] ?? null,
                'offline_grace_sec' => $data['offline_grace_sec'] ?? (int) config('smart_garden.presence.default_offline_grace_sec', 120),
                'is_active' => true,
                'is_synthetic' => false,
            ]);

            $defaults = DeviceConfig::defaultsForProfile($profile);
            $device->config()->create($defaults);
            $device->forceFill(['expected_sleep_sec' => $defaults['sleep_normal_sec']])->save();

            $plainToken = $device->issueNewToken();

            return [$device, $plainToken];
        });

        $device->load(['config', 'latestReading'])->loadCount(['activeAlerts', 'readings']);

        return response()->json([
            'device' => $this->serializeDevice($device),
            'api_token' => $plainToken,
            'token_notice' => 'Copy and store this device token securely now. It will not be shown again.',
        ], 201);
    }

    public function show(Device $device): JsonResponse
    {
        $device->load(['config', 'latestReading'])->loadCount(['activeAlerts', 'readings']);

        return response()->json([
            'device' => $this->serializeDevice($device),
            'config' => $device->config,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function update(UpdateDeviceRequest $request, Device $device): JsonResponse
    {
        $device->fill($request->validated())->save();
        $device->load(['config', 'latestReading'])->loadCount(['activeAlerts', 'readings']);

        return response()->json([
            'device' => $this->serializeDevice($device),
        ]);
    }

    public function destroy(Device $device): JsonResponse
    {
        $device->delete();

        return response()->json(['status' => 'deleted']);
    }

    public function rotateToken(Request $request, Device $device): JsonResponse
    {
        $plainToken = $device->issueNewToken();

        DeviceConnectionEvent::create([
            'device_id' => $device->id,
            'event_type' => 'token_rotated',
            'ip_address' => $request->ip(),
            'details' => ['rotated_by' => $request->user()?->email],
            'is_synthetic' => $device->is_synthetic,
            'occurred_at' => now(),
        ]);

        return response()->json([
            'device_id' => $device->id,
            'token_prefix' => $device->token_prefix,
            'api_token' => $plainToken,
            'token_notice' => 'Previous token has been revoked. Copy this new token now; it will not be displayed again.',
        ]);
    }

    public function revokeToken(Request $request, Device $device): JsonResponse
    {
        $device->revokeToken();

        DeviceConnectionEvent::create([
            'device_id' => $device->id,
            'event_type' => 'token_revoked',
            'ip_address' => $request->ip(),
            'details' => ['revoked_by' => $request->user()?->email],
            'is_synthetic' => $device->is_synthetic,
            'occurred_at' => now(),
        ]);

        return response()->json([
            'device_id' => $device->id,
            'status' => 'revoked',
            'token_revoked_at' => $device->token_revoked_at?->toIso8601String(),
        ]);
    }

    public function showConfig(Device $device): JsonResponse
    {
        $config = $device->config ?? $device->config()->create(DeviceConfig::defaultsForProfile('power_saving'));

        return response()->json([
            'config' => $config,
            'device_payload' => $config->toDevicePayload(),
            'profiles' => config('smart_garden.profiles'),
        ]);
    }

    public function updateConfig(UpdateDeviceConfigRequest $request, Device $device): JsonResponse
    {
        $config = $device->config ?? $device->config()->create(DeviceConfig::defaultsForProfile('power_saving'));
        $validated = $request->validated();

        $applyProfileDefaults = (bool) ($validated['apply_profile_defaults'] ?? false);
        unset($validated['apply_profile_defaults']);

        if ($applyProfileDefaults && isset($validated['operating_profile'])) {
            $profileSpec = config('smart_garden.profiles.'.$validated['operating_profile']);
            if (is_array($profileSpec)) {
                $validated['sleep_normal_sec'] ??= $profileSpec['sleep_normal_sec'];
                $validated['sleep_warning_sec'] ??= $profileSpec['sleep_warning_sec'];
                $validated['sleep_critical_sec'] ??= $profileSpec['sleep_critical_sec'];
                $validated['alert_cooldown_sec'] ??= $validated['operating_profile'] === 'demo' ? 120 : 1800;
            }
        }

        // Track calibration verification timestamp accurately
        if (array_key_exists('soil_calibration_verified', $validated)) {
            if ($validated['soil_calibration_verified'] && ! $config->soil_calibration_verified) {
                $validated['soil_calibration_verified_at'] = now();
            } elseif (! $validated['soil_calibration_verified']) {
                $validated['soil_calibration_verified_at'] = null;
            }
        }

        $config->fill($validated);
        $config->version = $config->version + 1;
        $config->save();

        return response()->json([
            'config' => $config->fresh(),
            'device_payload' => $config->toDevicePayload(),
        ]);
    }

    public function readings(Request $request, Device $device): JsonResponse
    {
        [$from, $to, $rangeLabel] = $this->resolveTimeWindow($request);
        $limit = min(max((int) $request->query('limit', 500), 10), 2000);

        $rows = TelemetryReading::query()
            ->where('device_id', $device->id)
            ->where(function ($q) use ($from, $to): void {
                $q->where(function ($q2) use ($from, $to): void {
                    $q2->whereNotNull('recorded_at')
                        ->whereBetween('recorded_at', [$from, $to]);
                })->orWhere(function ($q2) use ($from, $to): void {
                    $q2->whereNull('recorded_at')
                        ->whereBetween('received_at', [$from, $to]);
                });
            })
            ->orderByRaw('COALESCE(recorded_at, received_at) ASC')
            ->limit($limit)
            ->get();

        $device->loadMissing('config');

        return response()->json([
            'device_id' => $device->id,
            'device_uid' => $device->uid,
            'range' => $rangeLabel,
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'count' => $rows->count(),
            'soil_calibration_verified' => (bool) ($device->config?->soil_calibration_verified ?? false),
            'health_disclaimer' => config('smart_garden.health_score.disclaimer'),
            'readings' => $rows->map(fn (TelemetryReading $r) => [
                'id' => $r->id,
                'client_reading_id' => $r->client_reading_id,
                'recorded_at' => $r->recorded_at?->toIso8601String(),
                'received_at' => $r->received_at->toIso8601String(),
                'effective_time' => $r->effectiveTimestamp()->toIso8601String(),
                'timestamp_status' => $r->timestamp_status,
                'is_buffered' => $r->is_buffered,
                'is_stale' => $r->is_stale,
                'is_synthetic' => $r->is_synthetic,
                'temperature_c' => $r->temperature_c,
                'humidity_pct' => $r->humidity_pct,
                'soil_raw' => $r->soil_raw,
                'soil_pct' => $r->soil_pct,
                'potentiometer_raw' => $r->potentiometer_raw,
                'health_score' => $r->health_score,
                'health_status' => $r->health_status,
                'health_summary' => $r->health_summary,
                'health_breakdown' => $r->health_breakdown,
                'alert_level' => $r->alert_level,
                'sensor_fault_flags' => $r->sensor_fault_flags,
                'wifi_rssi' => $r->wifi_rssi,
                'sleep_sec_applied' => $r->sleep_sec_applied,
            ]),
        ]);
    }

    public function exportCsv(Request $request, Device $device): StreamedResponse
    {
        [$from, $to, $rangeLabel] = $this->resolveTimeWindow($request);
        $device->loadMissing('config');
        $calibrationVerified = (bool) ($device->config?->soil_calibration_verified ?? false);

        $filename = sprintf('smart-garden-%s-%s-%s.csv', $device->uid, $rangeLabel, now()->format('Ymd-His'));

        return response()->streamDownload(function () use ($device, $from, $to, $calibrationVerified): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'reading_id',
                'device_uid',
                'client_reading_id',
                'recorded_at_utc',
                'received_at_utc',
                'timestamp_status',
                'is_buffered',
                'is_stale',
                'is_synthetic',
                'temperature_c',
                'humidity_pct',
                'soil_raw',
                'soil_pct',
                'soil_calibration_verified',
                'potentiometer_raw',
                'health_score_heuristic',
                'health_status',
                'alert_level',
                'sensor_fault_flags',
                'wifi_rssi',
                'sleep_sec_applied',
            ]);

            TelemetryReading::query()
                ->where('device_id', $device->id)
                ->where(function ($q) use ($from, $to): void {
                    $q->where(function ($q2) use ($from, $to): void {
                        $q2->whereNotNull('recorded_at')
                            ->whereBetween('recorded_at', [$from, $to]);
                    })->orWhere(function ($q2) use ($from, $to): void {
                        $q2->whereNull('recorded_at')
                            ->whereBetween('received_at', [$from, $to]);
                    });
                })
                ->orderByRaw('COALESCE(recorded_at, received_at) ASC')
                ->chunk(250, function ($readings) use ($out, $device, $calibrationVerified): void {
                    foreach ($readings as $r) {
                        fputcsv($out, [
                            $r->id,
                            $device->uid,
                            $r->client_reading_id,
                            $r->recorded_at?->toIso8601String() ?? '',
                            $r->received_at->toIso8601String(),
                            $r->timestamp_status,
                            $r->is_buffered ? 'true' : 'false',
                            $r->is_stale ? 'true' : 'false',
                            $r->is_synthetic ? 'true' : 'false',
                            $r->temperature_c,
                            $r->humidity_pct,
                            $r->soil_raw,
                            $r->soil_pct,
                            $calibrationVerified ? 'true' : 'false',
                            $r->potentiometer_raw,
                            $r->health_score,
                            $r->health_status,
                            $r->alert_level,
                            $r->sensor_fault_flags,
                            $r->wifi_rssi,
                            $r->sleep_sec_applied,
                        ]);
                    }
                });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function connections(Device $device): JsonResponse
    {
        return response()->json([
            'device_id' => $device->id,
            'presence' => $this->presenceService->evaluate($device->loadMissing('config')),
            'connection_events' => $device->connectionEvents()->latest('occurred_at')->limit(50)->get(),
            'diagnostics' => $device->diagnostics()->latest('received_at')->limit(50)->get(),
        ]);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string}
     */
    private function resolveTimeWindow(Request $request): array
    {
        $now = CarbonImmutable::now();
        $range = (string) $request->query('range', '24h');

        if ($request->filled('from') && $request->filled('to')) {
            try {
                $from = CarbonImmutable::parse((string) $request->query('from'))->utc();
                $to = CarbonImmutable::parse((string) $request->query('to'))->utc();
                if ($from->lessThanOrEqualTo($to)) {
                    return [$from, $to, 'custom'];
                }
            } catch (\Throwable) {
                // Fall back to preset range
            }
        }

        return match ($range) {
            '1h' => [$now->subHour(), $now, '1h'],
            '6h' => [$now->subHours(6), $now, '6h'],
            '7d' => [$now->subDays(7), $now, '7d'],
            '30d' => [$now->subDays(30), $now, '30d'],
            default => [$now->subDay(), $now, '24h'],
        };
    }

    private function serializeDevice(Device $device): array
    {
        $presence = $this->presenceService->evaluate($device);

        return [
            'id' => $device->id,
            'uid' => $device->uid,
            'name' => $device->name,
            'location' => $device->location,
            'notes' => $device->notes,
            'firmware_version' => $device->firmware_version,
            'token_prefix' => $device->token_prefix,
            'has_active_token' => $device->api_token_hash !== null && $device->token_revoked_at === null,
            'token_last_used_at' => $device->token_last_used_at?->toIso8601String(),
            'is_active' => $device->is_active,
            'is_synthetic' => $device->is_synthetic,
            'last_seen_at' => $device->last_seen_at?->toIso8601String(),
            'last_sync_at' => $device->last_sync_at?->toIso8601String(),
            'last_reading_at' => $device->last_reading_at?->toIso8601String(),
            'last_sleep_mode' => $device->last_sleep_mode,
            'expected_sleep_sec' => $device->expected_sleep_sec,
            'offline_grace_sec' => $device->offline_grace_sec,
            'last_rssi' => $device->last_rssi,
            'presence' => $presence,
            'operating_profile' => $device->config?->operating_profile ?? 'power_saving',
            'soil_calibration_verified' => (bool) ($device->config?->soil_calibration_verified ?? false),
            'config_version' => $device->config?->version ?? 1,
            'active_alerts_count' => $device->active_alerts_count ?? $device->activeAlerts()->count(),
            'readings_count' => $device->readings_count ?? 0,
            'latest_reading' => $device->latestReading,
        ];
    }
}
