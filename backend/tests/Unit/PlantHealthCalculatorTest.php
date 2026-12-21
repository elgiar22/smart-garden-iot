<?php

namespace Tests\Unit;

use App\Models\DeviceConfig;
use App\Services\PlantHealthCalculator;
use Tests\TestCase;

class PlantHealthCalculatorTest extends TestCase
{
    public function test_optimal_readings_yield_100_healthy_with_provisional_calibration_flag(): void
    {
        $config = new DeviceConfig(DeviceConfig::defaultsForProfile('power_saving'));
        $calc = new PlantHealthCalculator;

        // Soil 2000 raw with dry=3200, wet=1200 => 60% (ideal), temp 24C (ideal), humidity 55% (ideal)
        $result = $calc->evaluate(24.0, 55.0, 2000, $config, 0);

        $this->assertSame(60.0, $result['soil_pct']);
        $this->assertSame(100, $result['health_score']);
        $this->assertSame('healthy', $result['health_status']);
        $this->assertTrue($result['health_breakdown']['is_heuristic']);
        $this->assertTrue($result['health_breakdown']['soil_calibration_provisional']);
    }

    public function test_dry_soil_and_high_temperature_lower_score_with_explainable_reasons(): void
    {
        $config = new DeviceConfig(DeviceConfig::defaultsForProfile('demo'));
        $config->soil_calibration_verified = true;
        $calc = new PlantHealthCalculator;

        // Soil raw 3000 => 10% (critical dry), Temp 39C (critical high), Humidity 25% (warning low)
        $result = $calc->evaluate(39.0, 25.0, 3000, $config, 0);

        $this->assertSame(10.0, $result['soil_pct']);
        $this->assertLessThan(45, $result['health_score']);
        $this->assertSame('critical', $result['health_status']);
        $this->assertFalse($result['health_breakdown']['soil_calibration_provisional']);
        $this->assertStringContainsString('Soil critically dry', $result['health_summary']);
        $this->assertStringContainsString('Temperature critically high', $result['health_summary']);
    }

    public function test_sensor_rail_fault_and_missing_dht_return_unknown_health(): void
    {
        $config = new DeviceConfig(DeviceConfig::defaultsForProfile('power_saving'));
        $calc = new PlantHealthCalculator;

        $result = $calc->evaluate(null, null, 4095, $config, 5);

        $this->assertNull($result['soil_pct']);
        $this->assertNull($result['health_score']);
        $this->assertSame('unknown', $result['health_status']);
    }
}
