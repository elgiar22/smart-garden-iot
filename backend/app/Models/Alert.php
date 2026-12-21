<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Alert extends Model
{
    protected $fillable = [
        'device_id',
        'telemetry_reading_id',
        'type',
        'severity',
        'status',
        'source',
        'fingerprint',
        'title',
        'message',
        'metric_value',
        'notified_channels',
        'is_synthetic',
        'triggered_at',
        'last_seen_at',
        'occurrence_count',
        'acknowledged_at',
        'acknowledged_by',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'metric_value' => 'float',
            'notified_channels' => 'array',
            'is_synthetic' => 'boolean',
            'triggered_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'occurrence_count' => 'integer',
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function reading(): BelongsTo
    {
        return $this->belongsTo(TelemetryReading::class, 'telemetry_reading_id');
    }

    public function acknowledgedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }
}
