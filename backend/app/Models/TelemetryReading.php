<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TelemetryReading extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'device_id',
        'client_reading_id',
        'recorded_at',
        'raw_device_timestamp',
        'timestamp_status',
        'received_at',
        'is_buffered',
        'is_stale',
        'is_synthetic',
        'temperature_c',
        'humidity_pct',
        'soil_raw',
        'soil_pct',
        'potentiometer_raw',
        'health_score',
        'health_status',
        'health_summary',
        'health_breakdown',
        'alert_level',
        'sensor_fault_flags',
        'config_version_used',
        'wifi_rssi',
        'sleep_sec_applied',
        'firmware_health_score',
    ];

    protected function casts(): array
    {
        return [
            'recorded_at' => 'datetime',
            'received_at' => 'datetime',
            'is_buffered' => 'boolean',
            'is_stale' => 'boolean',
            'is_synthetic' => 'boolean',
            'temperature_c' => 'float',
            'humidity_pct' => 'float',
            'soil_raw' => 'integer',
            'soil_pct' => 'float',
            'potentiometer_raw' => 'integer',
            'health_score' => 'integer',
            'health_breakdown' => 'array',
            'sensor_fault_flags' => 'integer',
            'config_version_used' => 'integer',
            'wifi_rssi' => 'integer',
            'sleep_sec_applied' => 'integer',
            'firmware_health_score' => 'integer',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function effectiveTimestamp(): CarbonInterface
    {
        return $this->recorded_at ?? $this->received_at;
    }
}
