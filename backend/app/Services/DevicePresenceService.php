<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\Device;
use App\Models\DeviceConnectionEvent;
use Carbon\CarbonImmutable;

class DevicePresenceService
{
    /**
     * Compute sleep-aware device status accounting for the device's active sleep interval + grace window.
     *
     * @return array{
     *   status: string,
     *   label: string,
     *   expected_sleep_sec: int,
     *   offline_grace_sec: int,
     *   next_expected_wake_at: ?string,
     *   seconds_until_wake: ?int,
     *   overdue_seconds: int,
     *   is_overdue: bool
     * }
     */
    public function evaluate(Device $device, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $expectedSleep = $device->expected_sleep_sec
            ?? $device->config?->sleep_normal_sec
            ?? 900;
        $grace = $device->offline_grace_sec ?? (int) config('smart_garden.presence.default_offline_grace_sec', 120);
        $onlineWindow = (int) config('smart_garden.presence.online_active_window_sec', 90);

        if ($device->last_seen_at === null) {
            return [
                'status' => 'offline',
                'label' => 'Provisioned (Never Connected)',
                'expected_sleep_sec' => $expectedSleep,
                'offline_grace_sec' => $grace,
                'next_expected_wake_at' => null,
                'seconds_until_wake' => null,
                'overdue_seconds' => 0,
                'is_overdue' => false,
            ];
        }

        $lastSeen = CarbonImmutable::instance($device->last_seen_at);
        $elapsed = max(0, (int) $lastSeen->diffInSeconds($now, false));
        $deadline = $lastSeen->addSeconds($expectedSleep + $grace);
        $nextWake = $lastSeen->addSeconds($expectedSleep);

        if ($device->last_reported_state === 'sleeping') {
            if ($now->lessThanOrEqualTo($deadline)) {
                return [
                    'status' => 'sleeping',
                    'label' => 'Deep Sleep',
                    'expected_sleep_sec' => $expectedSleep,
                    'offline_grace_sec' => $grace,
                    'next_expected_wake_at' => $nextWake->toIso8601String(),
                    'seconds_until_wake' => max(0, (int) $now->diffInSeconds($nextWake, false)),
                    'overdue_seconds' => 0,
                    'is_overdue' => false,
                ];
            }

            return [
                'status' => 'offline',
                'label' => 'Offline (Missed Wake)',
                'expected_sleep_sec' => $expectedSleep,
                'offline_grace_sec' => $grace,
                'next_expected_wake_at' => $nextWake->toIso8601String(),
                'seconds_until_wake' => 0,
                'overdue_seconds' => max(1, (int) $deadline->diffInSeconds($now, false)),
                'is_overdue' => true,
            ];
        }

        if ($elapsed <= $onlineWindow) {
            return [
                'status' => 'online',
                'label' => 'Online',
                'expected_sleep_sec' => $expectedSleep,
                'offline_grace_sec' => $grace,
                'next_expected_wake_at' => $nextWake->toIso8601String(),
                'seconds_until_wake' => max(0, (int) $now->diffInSeconds($nextWake, false)),
                'overdue_seconds' => 0,
                'is_overdue' => false,
            ];
        }

        if ($now->lessThanOrEqualTo($deadline)) {
            return [
                'status' => 'sleeping',
                'label' => 'Sleeping (Expected Interval)',
                'expected_sleep_sec' => $expectedSleep,
                'offline_grace_sec' => $grace,
                'next_expected_wake_at' => $nextWake->toIso8601String(),
                'seconds_until_wake' => max(0, (int) $now->diffInSeconds($nextWake, false)),
                'overdue_seconds' => 0,
                'is_overdue' => false,
            ];
        }

        return [
            'status' => 'offline',
            'label' => 'Offline',
            'expected_sleep_sec' => $expectedSleep,
            'offline_grace_sec' => $grace,
            'next_expected_wake_at' => $nextWake->toIso8601String(),
            'seconds_until_wake' => 0,
            'overdue_seconds' => max(1, (int) $deadline->diffInSeconds($now, false)),
            'is_overdue' => true,
        ];
    }

    public function resolveOfflineAlert(Device $device, CarbonImmutable $now): void
    {
        Alert::query()
            ->where('device_id', $device->id)
            ->where('type', 'device_offline')
            ->whereIn('status', ['active', 'acknowledged'])
            ->update([
                'status' => 'resolved',
                'resolved_at' => $now,
            ]);
    }

    /**
     * Scan active devices and open deduplicated device_offline alerts for overdue nodes.
     */
    public function detectOfflineDevices(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $created = 0;

        $devices = Device::query()
            ->with('config')
            ->where('is_active', true)
            ->whereNotNull('last_seen_at')
            ->get();

        foreach ($devices as $device) {
            $presence = $this->evaluate($device, $now);
            if (! $presence['is_overdue']) {
                continue;
            }

            $existing = Alert::query()
                ->where('device_id', $device->id)
                ->where('fingerprint', 'presence:device_offline')
                ->whereIn('status', ['active', 'acknowledged'])
                ->first();

            if ($existing !== null) {
                $existing->forceFill([
                    'last_seen_at' => $now,
                    'message' => sprintf(
                        'Device missed expected wake window (%ds sleep + %ds grace) by %d seconds.',
                        $presence['expected_sleep_sec'],
                        $presence['offline_grace_sec'],
                        $presence['overdue_seconds'],
                    ),
                ])->save();

                continue;
            }

            Alert::create([
                'device_id' => $device->id,
                'type' => 'device_offline',
                'severity' => 'critical',
                'status' => 'active',
                'source' => 'offline_monitor',
                'fingerprint' => 'presence:device_offline',
                'title' => 'Device Offline (Missed Expected Wake)',
                'message' => sprintf(
                    'Device missed expected wake window (%ds sleep + %ds grace) by %d seconds.',
                    $presence['expected_sleep_sec'],
                    $presence['offline_grace_sec'],
                    $presence['overdue_seconds'],
                ),
                'metric_value' => (float) $presence['overdue_seconds'],
                'notified_channels' => [],
                'is_synthetic' => $device->is_synthetic,
                'triggered_at' => $now,
                'last_seen_at' => $now,
                'occurrence_count' => 1,
            ]);

            DeviceConnectionEvent::create([
                'device_id' => $device->id,
                'event_type' => 'offline_detected',
                'sleep_mode' => $device->last_sleep_mode,
                'sleep_sec' => $presence['expected_sleep_sec'],
                'details' => ['overdue_seconds' => $presence['overdue_seconds']],
                'is_synthetic' => $device->is_synthetic,
                'occurred_at' => $now,
            ]);

            $created++;
        }

        return $created;
    }
}
