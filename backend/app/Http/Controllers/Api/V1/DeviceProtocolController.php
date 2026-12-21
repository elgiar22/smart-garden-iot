<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\DeviceDiagnosticRequest;
use App\Http\Requests\DeviceHeartbeatRequest;
use App\Models\Alert;
use App\Models\Device;
use App\Models\DeviceConfig;
use App\Models\DeviceConnectionEvent;
use App\Models\DeviceDiagnostic;
use App\Services\DevicePresenceService;
use App\Services\TimestampResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DeviceProtocolController extends Controller
{
    public function __construct(
        private readonly DevicePresenceService $presenceService,
        private readonly TimestampResolver $timestampResolver,
    ) {}

    /**
     * GET /api/v1/device/config
     * Retrieved and validated by ESP32 BEFORE evaluating readings, health score, alerts, and sleep interval.
     */
    public function config(Request $request): Response
    {
        /** @var Device $device */
        $device = $request->attributes->get('device');
        $config = $device->config ?? $device->config()->create(DeviceConfig::defaultsForProfile('power_saving'));

        $now = CarbonImmutable::now();
        $device->forceFill([
            'last_seen_at' => $now,
            'token_last_used_at' => $now,
            'last_ip' => $request->ip(),
        ])->save();

        $etag = '"cfg-v'.$config->version.'"';
        $requestedVersion = $request->query('version');
        $ifNoneMatch = trim((string) $request->header('If-None-Match', ''));

        if (
            ($requestedVersion !== null && (int) $requestedVersion === $config->version)
            || ($ifNoneMatch !== '' && $ifNoneMatch === $etag)
        ) {
            return response('', 304, [
                'ETag' => $etag,
                'X-Config-Version' => (string) $config->version,
                'X-Server-Time' => $now->toIso8601String(),
            ]);
        }

        return response()->json($config->toDevicePayload(), 200, [
            'ETag' => $etag,
            'X-Config-Version' => (string) $config->version,
        ]);
    }

    /**
     * POST /api/v1/device/heartbeat
     * Reports device wake/sleep transitions, Wi-Fi RSSI, heap, and expected sleep interval.
     */
    public function heartbeat(DeviceHeartbeatRequest $request): JsonResponse
    {
        /** @var Device $device */
        $device = $request->attributes->get('device');
        $data = $request->validated();
        $now = CarbonImmutable::now();

        $updates = [
            'last_seen_at' => $now,
            'token_last_used_at' => $now,
            'last_reported_state' => $data['state'],
            'last_ip' => $request->ip(),
        ];

        if (isset($data['sleep_mode'])) {
            $updates['last_sleep_mode'] = $data['sleep_mode'];
        }
        if (isset($data['expected_sleep_sec'])) {
            $updates['expected_sleep_sec'] = $data['expected_sleep_sec'];
        }
        if (isset($data['wifi_rssi'])) {
            $updates['last_rssi'] = $data['wifi_rssi'];
        }
        if (isset($data['firmware_version'])) {
            $updates['firmware_version'] = $data['firmware_version'];
        }

        $device->forceFill($updates)->save();
        $this->presenceService->resolveOfflineAlert($device, $now);

        DeviceConnectionEvent::create([
            'device_id' => $device->id,
            'event_type' => $data['state'] === 'sleeping' ? 'entering_sleep' : 'heartbeat',
            'sleep_mode' => $data['sleep_mode'] ?? $device->last_sleep_mode,
            'sleep_sec' => $data['expected_sleep_sec'] ?? $device->expected_sleep_sec,
            'wifi_rssi' => $data['wifi_rssi'] ?? $device->last_rssi,
            'buffered_count' => (int) ($data['buffered_count'] ?? 0),
            'ip_address' => $request->ip(),
            'details' => isset($data['free_heap']) ? ['free_heap' => $data['free_heap']] : null,
            'is_synthetic' => $device->is_synthetic,
            'occurred_at' => $now,
        ]);

        $device->loadMissing('config');

        return response()->json([
            'status' => 'ok',
            'presence' => $this->presenceService->evaluate($device, $now),
            'config_version' => $device->config?->version ?? 1,
            'server_time' => $now->toIso8601String(),
        ]);
    }

    /**
     * POST /api/v1/device/diagnostics
     * Records device errors, boot faults, and diagnostic context.
     */
    public function diagnostics(DeviceDiagnosticRequest $request): JsonResponse
    {
        /** @var Device $device */
        $device = $request->attributes->get('device');
        $data = $request->validated();
        $now = CarbonImmutable::now();

        $timeInfo = $this->timestampResolver->resolve($data['occurred_at'] ?? null, $now);

        $diagnostic = DeviceDiagnostic::create([
            'device_id' => $device->id,
            'level' => $data['level'],
            'code' => strtoupper($data['code']),
            'message' => $data['message'],
            'context' => $data['context'] ?? null,
            'occurred_at' => $timeInfo['recorded_at'],
            'timestamp_status' => $timeInfo['timestamp_status'],
            'received_at' => $now,
            'is_synthetic' => $device->is_synthetic,
        ]);

        $device->forceFill([
            'last_seen_at' => $now,
            'token_last_used_at' => $now,
            'last_ip' => $request->ip(),
        ])->save();

        // Only open a persistent alert if the diagnostic is critical/error AND not an old historical timestamp
        $isOld = $timeInfo['recorded_at'] !== null
            && $timeInfo['recorded_at']->diffInSeconds($now, false) > 600;

        if (in_array($data['level'], ['error', 'critical'], true) && ! $isOld) {
            $fingerprint = 'diagnostic:'.strtolower($diagnostic->code);
            $existing = Alert::query()
                ->where('device_id', $device->id)
                ->where('fingerprint', $fingerprint)
                ->whereIn('status', ['active', 'acknowledged'])
                ->first();

            if ($existing !== null) {
                $existing->forceFill([
                    'message' => $diagnostic->message,
                    'last_seen_at' => $now,
                    'occurrence_count' => $existing->occurrence_count + 1,
                ])->save();
            } else {
                Alert::create([
                    'device_id' => $device->id,
                    'type' => 'device_diagnostic',
                    'severity' => $data['level'] === 'critical' ? 'critical' : 'warning',
                    'status' => 'active',
                    'source' => 'device_diagnostic',
                    'fingerprint' => $fingerprint,
                    'title' => 'Device Diagnostic: '.$diagnostic->code,
                    'message' => $diagnostic->message,
                    'notified_channels' => [],
                    'is_synthetic' => $device->is_synthetic,
                    'triggered_at' => $timeInfo['recorded_at'] ?? $now,
                    'last_seen_at' => $now,
                    'occurrence_count' => 1,
                ]);
            }
        }

        return response()->json([
            'status' => 'recorded',
            'diagnostic_id' => $diagnostic->id,
            'timestamp_status' => $diagnostic->timestamp_status,
            'server_time' => $now->toIso8601String(),
        ], 201);
    }
}
