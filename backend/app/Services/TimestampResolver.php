<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Throwable;

class TimestampResolver
{
    /**
     * Validate a device-supplied timestamp WITHOUT fabricating measurement time
     * when the device clock is missing or unreliable (e.g. unsynced 1970 RTC).
     *
     * @return array{recorded_at: ?CarbonImmutable, timestamp_status: string, raw_device_timestamp: ?string}
     */
    public function resolve(mixed $rawTimestamp, CarbonImmutable $receivedAt): array
    {
        if ($rawTimestamp === null || $rawTimestamp === '') {
            return [
                'recorded_at' => null,
                'timestamp_status' => 'missing',
                'raw_device_timestamp' => null,
            ];
        }

        $rawString = is_scalar($rawTimestamp) ? trim((string) $rawTimestamp) : '';
        if ($rawString === '') {
            return [
                'recorded_at' => null,
                'timestamp_status' => 'missing',
                'raw_device_timestamp' => null,
            ];
        }

        $parsed = null;
        try {
            if (is_numeric($rawString)) {
                $epoch = (int) $rawString;
                if ($epoch > 0) {
                    $parsed = CarbonImmutable::createFromTimestampUTC($epoch);
                }
            } else {
                $parsed = CarbonImmutable::parse($rawString)->utc();
            }
        } catch (Throwable) {
            $parsed = null;
        }

        $minYear = (int) config('smart_garden.timestamp.min_valid_year', 2024);
        $maxFutureDrift = (int) config('smart_garden.timestamp.max_future_drift_sec', 300);

        if (
            $parsed === null
            || $parsed->year < $minYear
            || $parsed->greaterThan($receivedAt->addSeconds($maxFutureDrift))
        ) {
            return [
                'recorded_at' => null,
                'timestamp_status' => 'unreliable',
                'raw_device_timestamp' => substr($rawString, 0, 64),
            ];
        }

        return [
            'recorded_at' => $parsed,
            'timestamp_status' => 'verified',
            'raw_device_timestamp' => substr($rawString, 0, 64),
        ];
    }

    /**
     * Determine whether an incoming reading is outdated/stale and therefore
     * must NOT trigger misleading current alerts or rewind current device presence.
     */
    public function isStale(
        ?CarbonImmutable $recordedAt,
        CarbonImmutable $receivedAt,
        bool $isBuffered,
        ?CarbonImmutable $deviceLastReadingAt,
        int $expectedSleepSec,
    ): bool {
        // Buffered reading without a reliable measurement timestamp cannot be trusted as "current"
        if ($isBuffered && $recordedAt === null) {
            return true;
        }

        // Any reading strictly older than the device's already-ingested latest reading is stale
        if ($recordedAt !== null && $deviceLastReadingAt !== null && $recordedAt->lessThan($deviceLastReadingAt)) {
            return true;
        }

        if ($recordedAt !== null) {
            $multiplier = (int) config('smart_garden.timestamp.stale_multiplier', 2);
            $minWindow = (int) config('smart_garden.timestamp.min_stale_window_sec', 300);
            $maxFreshAge = max($expectedSleepSec * $multiplier, $minWindow);
            $ageSec = $recordedAt->diffInSeconds($receivedAt, false);

            if ($ageSec > $maxFreshAge) {
                return true;
            }
        }

        return false;
    }
}
