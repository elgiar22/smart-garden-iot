<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceConnectionEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'device_id',
        'event_type',
        'sleep_mode',
        'sleep_sec',
        'wifi_rssi',
        'buffered_count',
        'ip_address',
        'details',
        'is_synthetic',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'sleep_sec' => 'integer',
            'wifi_rssi' => 'integer',
            'buffered_count' => 'integer',
            'details' => 'array',
            'is_synthetic' => 'boolean',
            'occurred_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
