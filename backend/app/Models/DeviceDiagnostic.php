<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceDiagnostic extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'device_id',
        'level',
        'code',
        'message',
        'context',
        'occurred_at',
        'timestamp_status',
        'received_at',
        'is_synthetic',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'occurred_at' => 'datetime',
            'received_at' => 'datetime',
            'is_synthetic' => 'boolean',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
