<?php

namespace App\Services;

use App\Models\DeviceConfig;

class PlantHealthCalculator
{
    /**
     * Map raw 12-bit ESP32 ADC soil reading (0..4095) to calibrated moisture percentage (0..100).
     * Returns null when the reading is absent or hits open/short-circuit ADC rails (0 or 4095).
     */
    public function calibrateSoil(?int $soilRaw, DeviceConfig $config): ?float
    {
        if ($soilRaw === null || $soilRaw <= 0 || $soilRaw >= 4095) {
            return null;
        }

        $dry = $config->soil_dry_raw;
        $wet = $config->soil_wet_raw;

        if ($dry === $wet) {
            return null;
        }

        $pct = (($dry - $soilRaw) / ($dry - $wet)) * 100.0;
        $clamped = max(0.0, min(100.0, $pct));

        return round($clamped, 2);
    }

    /**
     * Deterministic, explainable 0–100 environmental heuristic shared between backend and firmware.
     *
     * @return array{
     *   soil_pct: ?float,
     *   health_score: ?int,
     *   health_status: string,
     *   health_summary: string,
     *   health_breakdown: array<string, mixed>
     * }
     */
    public function evaluate(
        ?float $temperatureC,
        ?float $humidityPct,
        ?int $soilRaw,
        DeviceConfig $config,
        int $faultFlags = 0,
    ): array {
        $dhtFaultBit = (int) config('smart_garden.sensor_fault_bits.dht_read_failed', 1);
        $dhtRangeBit = (int) config('smart_garden.sensor_fault_bits.dht_out_of_range', 2);
        $soilFaultBit = (int) config('smart_garden.sensor_fault_bits.soil_adc_fault', 4);

        $dhtValid = $temperatureC !== null
            && $humidityPct !== null
            && ($faultFlags & ($dhtFaultBit | $dhtRangeBit)) === 0
            && $temperatureC >= -10.0 && $temperatureC <= 70.0
            && $humidityPct >= 0.0 && $humidityPct <= 100.0;

        $soilValid = ($faultFlags & $soilFaultBit) === 0;
        $soilPct = $soilValid ? $this->calibrateSoil($soilRaw, $config) : null;

        $soilScore = $soilPct !== null ? $this->scoreSoil($soilPct, $config) : null;
        $tempScore = $dhtValid ? $this->scoreBand(
            $temperatureC,
            $config->temp_crit_low,
            $config->temp_warn_low,
            $config->temp_warn_high,
            $config->temp_crit_high,
        ) : null;
        $humidityScore = $dhtValid ? $this->scoreBand(
            $humidityPct,
            $config->humidity_crit_low,
            $config->humidity_warn_low,
            $config->humidity_warn_high,
            $config->humidity_crit_high,
        ) : null;

        $weightedSum = 0.0;
        $activeWeight = 0;

        if ($soilScore !== null && $config->weight_soil > 0) {
            $weightedSum += $soilScore * $config->weight_soil;
            $activeWeight += $config->weight_soil;
        }
        if ($tempScore !== null && $config->weight_temp > 0) {
            $weightedSum += $tempScore * $config->weight_temp;
            $activeWeight += $config->weight_temp;
        }
        if ($humidityScore !== null && $config->weight_humidity > 0) {
            $weightedSum += $humidityScore * $config->weight_humidity;
            $activeWeight += $config->weight_humidity;
        }

        $score = $activeWeight > 0 ? (int) round($weightedSum / $activeWeight) : null;
        $status = $this->statusForScore($score);
        $reasons = $this->buildReasons($soilPct, $temperatureC, $humidityPct, $dhtValid, $config);

        return [
            'soil_pct' => $soilPct,
            'health_score' => $score,
            'health_status' => $status,
            'health_summary' => $reasons === [] ? 'All monitored environmental parameters are within optimal bands.' : implode('; ', $reasons),
            'health_breakdown' => [
                'is_heuristic' => true,
                'disclaimer' => config('smart_garden.health_score.disclaimer'),
                'soil_calibration_provisional' => ! $config->soil_calibration_verified,
                'components' => [
                    'soil' => ['score' => $soilScore !== null ? round($soilScore, 1) : null, 'weight' => $config->weight_soil, 'value' => $soilPct],
                    'temperature' => ['score' => $tempScore !== null ? round($tempScore, 1) : null, 'weight' => $config->weight_temp, 'value' => $dhtValid ? $temperatureC : null],
                    'humidity' => ['score' => $humidityScore !== null ? round($humidityScore, 1) : null, 'weight' => $config->weight_humidity, 'value' => $dhtValid ? $humidityPct : null],
                ],
                'active_weight_total' => $activeWeight,
                'reasons' => $reasons,
            ],
        ];
    }

    private function scoreSoil(float $soilPct, DeviceConfig $config): float
    {
        if ($soilPct >= $config->soil_warn_low && $soilPct <= $config->soil_warn_high) {
            return 100.0;
        }

        if ($soilPct < $config->soil_warn_low) {
            if ($soilPct >= $config->soil_crit_low) {
                $span = max(1.0, $config->soil_warn_low - $config->soil_crit_low);

                return 40.0 + (60.0 * (($soilPct - $config->soil_crit_low) / $span));
            }

            $critSpan = max(5.0, $config->soil_crit_low);

            return max(0.0, 40.0 * ($soilPct / $critSpan));
        }

        // Over-saturated soil above soil_warn_high decays gracefully from 100 -> 50 at 100%
        $highSpan = max(1.0, 100.0 - $config->soil_warn_high);

        return max(50.0, 100.0 - (50.0 * (($soilPct - $config->soil_warn_high) / $highSpan)));
    }

    private function scoreBand(
        float $value,
        float $critLow,
        float $warnLow,
        float $warnHigh,
        float $critHigh,
    ): float {
        if ($value >= $warnLow && $value <= $warnHigh) {
            return 100.0;
        }

        if ($value < $warnLow) {
            if ($value >= $critLow) {
                $span = max(1.0, $warnLow - $critLow);

                return 40.0 + (60.0 * (($value - $critLow) / $span));
            }

            $margin = max(5.0, ($warnLow - $critLow) * 0.75);

            return max(0.0, 40.0 * (1.0 - (($critLow - $value) / $margin)));
        }

        if ($value <= $critHigh) {
            $span = max(1.0, $critHigh - $warnHigh);

            return 40.0 + (60.0 * (($critHigh - $value) / $span));
        }

        $margin = max(5.0, ($critHigh - $warnHigh) * 0.75);

        return max(0.0, 40.0 * (1.0 - (($value - $critHigh) / $margin)));
    }

    private function statusForScore(?int $score): string
    {
        if ($score === null) {
            return 'unknown';
        }

        if ($score >= 75) {
            return 'healthy';
        }

        if ($score >= 45) {
            return 'warning';
        }

        return 'critical';
    }

    /**
     * @return list<string>
     */
    private function buildReasons(
        ?float $soilPct,
        ?float $temperatureC,
        ?float $humidityPct,
        bool $dhtValid,
        DeviceConfig $config,
    ): array {
        $reasons = [];

        if ($soilPct === null) {
            $reasons[] = 'Soil moisture sensor reading unavailable';
        } elseif ($soilPct < $config->soil_crit_low) {
            $reasons[] = sprintf('Soil critically dry (%.1f%%)', $soilPct);
        } elseif ($soilPct < $config->soil_warn_low) {
            $reasons[] = sprintf('Soil moisture low (%.1f%%)', $soilPct);
        } elseif ($soilPct > $config->soil_warn_high) {
            $reasons[] = sprintf('Soil oversaturated (%.1f%%)', $soilPct);
        }

        if (! $dhtValid) {
            $reasons[] = 'DHT11 temperature/humidity reading unavailable';
        } else {
            if ($temperatureC > $config->temp_crit_high) {
                $reasons[] = sprintf('Temperature critically high (%.1f°C)', $temperatureC);
            } elseif ($temperatureC > $config->temp_warn_high) {
                $reasons[] = sprintf('Temperature elevated (%.1f°C)', $temperatureC);
            } elseif ($temperatureC < $config->temp_crit_low) {
                $reasons[] = sprintf('Temperature critically low (%.1f°C)', $temperatureC);
            } elseif ($temperatureC < $config->temp_warn_low) {
                $reasons[] = sprintf('Temperature cool (%.1f°C)', $temperatureC);
            }

            if ($humidityPct < $config->humidity_crit_low) {
                $reasons[] = sprintf('Humidity critically low (%.1f%%)', $humidityPct);
            } elseif ($humidityPct < $config->humidity_warn_low) {
                $reasons[] = sprintf('Humidity low (%.1f%%)', $humidityPct);
            } elseif ($humidityPct > $config->humidity_crit_high) {
                $reasons[] = sprintf('Humidity critically high (%.1f%%)', $humidityPct);
            } elseif ($humidityPct > $config->humidity_warn_high) {
                $reasons[] = sprintf('Humidity high (%.1f%%)', $humidityPct);
            }
        }

        return $reasons;
    }
}
