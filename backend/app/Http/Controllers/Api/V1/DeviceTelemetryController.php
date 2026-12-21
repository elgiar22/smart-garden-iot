<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\IngestTelemetryRequest;
use App\Models\Device;
use App\Models\DeviceConnectionEvent;
use App\Services\TelemetryIngestionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class DeviceTelemetryController extends Controller
{
    public function __construct(
        private readonly TelemetryIngestionService $ingestionService,
    ) {}

    /**
     * POST /api/v1/telemetry
     * Single telemetry ingestion with idempotent client_reading_id handling.
     */
    public function store(IngestTelemetryRequest $request): JsonResponse
    {
        /** @var Device $device */
        $device = $request->attributes->get('device');
        $result = $this->ingestionService->ingestSingle(
            $device,
            $request->validated(),
            $request->ip(),
            true,
        );

        $device->refresh()->loadMissing('config');
        $statusCode = $result['status'] === 'created' ? 201 : 200;

        return response()->json([
            'status' => $result['status'],
            'acknowledged' => true,
            'client_reading_id' => $result['client_reading_id'],
            'reading_id' => $result['reading_id'],
            'is_stale' => $result['is_stale'],
            'timestamp_status' => $result['timestamp_status'],
            'health_score' => $result['health_score'],
            'health_status' => $result['health_status'],
            'alert_level' => $result['alert_level'],
            'recommended_sleep_sec' => $result['recommended_sleep_sec'],
            'config_version' => $device->config?->version ?? 1,
            'server_time' => now()->toIso8601String(),
        ], $statusCode);
    }

    /**
     * POST /api/v1/telemetry/batch
     * Synchronize buffered offline readings with explicit per-item acknowledgments.
     * Firmware MUST only remove client_reading_ids listed in `acknowledged_ids`
     * (items confirmed as `created` or `duplicate`), never deleting rejected items silently.
     */
    public function batch(Request $request): JsonResponse
    {
        /** @var Device $device */
        $device = $request->attributes->get('device');

        $envelope = Validator::make($request->all(), [
            'readings' => ['required', 'array', 'min:1', 'max:50'],
            'readings.*' => ['array'],
        ]);

        if ($envelope->fails()) {
            return response()->json([
                'message' => 'Invalid batch telemetry envelope.',
                'errors' => $envelope->errors(),
            ], 422);
        }

        $items = $request->input('readings', []);
        $itemRules = IngestTelemetryRequest::telemetryItemRules();

        $results = [];
        $acknowledgedIds = [];
        $acceptedCount = 0;
        $duplicateCount = 0;
        $rejectedCount = 0;

        foreach ($items as $index => $item) {
            $rawId = is_array($item) && isset($item['client_reading_id']) && is_scalar($item['client_reading_id'])
                ? (string) $item['client_reading_id']
                : null;

            $validator = Validator::make(is_array($item) ? $item : [], $itemRules);
            if ($validator->fails()) {
                $rejectedCount++;
                $results[] = [
                    'index' => $index,
                    'client_reading_id' => $rawId,
                    'status' => 'rejected',
                    'acknowledged' => false,
                    'errors' => $validator->errors()->toArray(),
                ];

                continue;
            }

            $validated = $validator->validated();
            $validated['is_buffered'] = $validated['is_buffered'] ?? true;

            $ingested = $this->ingestionService->ingestSingle(
                $device,
                $validated,
                $request->ip(),
                false,
            );

            if ($ingested['status'] === 'created') {
                $acceptedCount++;
            } else {
                $duplicateCount++;
            }

            $acknowledgedIds[] = $ingested['client_reading_id'];
            $results[] = [
                'index' => $index,
                'client_reading_id' => $ingested['client_reading_id'],
                'status' => $ingested['status'],
                'acknowledged' => true,
                'reading_id' => $ingested['reading_id'],
                'is_stale' => $ingested['is_stale'],
                'timestamp_status' => $ingested['timestamp_status'],
            ];
        }

        $now = CarbonImmutable::now();
        $device->forceFill([
            'last_seen_at' => $now,
            'last_sync_at' => $now,
            'token_last_used_at' => $now,
            'last_ip' => $request->ip(),
        ])->save();

        DeviceConnectionEvent::create([
            'device_id' => $device->id,
            'event_type' => 'batch_sync',
            'sleep_mode' => $device->last_sleep_mode,
            'sleep_sec' => $device->expected_sleep_sec,
            'wifi_rssi' => $device->last_rssi,
            'buffered_count' => $acceptedCount + $duplicateCount,
            'ip_address' => $request->ip(),
            'details' => [
                'accepted' => $acceptedCount,
                'duplicates' => $duplicateCount,
                'rejected' => $rejectedCount,
            ],
            'is_synthetic' => $device->is_synthetic,
            'occurred_at' => $now,
        ]);

        $device->refresh()->loadMissing('config');

        return response()->json([
            'status' => $rejectedCount === 0 ? 'ok' : ($acknowledgedIds !== [] ? 'partial' : 'rejected'),
            'acknowledged_ids' => $acknowledgedIds,
            'accepted_count' => $acceptedCount,
            'duplicate_count' => $duplicateCount,
            'rejected_count' => $rejectedCount,
            'results' => $results,
            'config_version' => $device->config?->version ?? 1,
            'server_time' => $now->toIso8601String(),
        ], $rejectedCount > 0 && $acknowledgedIds === [] ? 422 : 200);
    }
}
