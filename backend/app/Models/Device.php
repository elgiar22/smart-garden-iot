<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Device extends Model
{
    use HasFactory;

    protected $fillable = [
        'uid',
        'name',
        'location',
        'notes',
        'firmware_version',
        'api_token_hash',
        'token_prefix',
        'token_last_used_at',
        'token_revoked_at',
        'is_active',
        'is_synthetic',
        'last_seen_at',
        'last_sync_at',
        'last_reading_at',
        'last_reported_state',
        'last_sleep_mode',
        'expected_sleep_sec',
        'offline_grace_sec',
        'last_rssi',
        'last_ip',
    ];

    protected $hidden = [
        'api_token_hash',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_synthetic' => 'boolean',
            'token_last_used_at' => 'datetime',
            'token_revoked_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_sync_at' => 'datetime',
            'last_reading_at' => 'datetime',
            'expected_sleep_sec' => 'integer',
            'offline_grace_sec' => 'integer',
            'last_rssi' => 'integer',
        ];
    }

    public function config(): HasOne
    {
        return $this->hasOne(DeviceConfig::class);
    }

    public function readings(): HasMany
    {
        return $this->hasMany(TelemetryReading::class);
    }

    public function latestReading(): HasOne
    {
        return $this->hasOne(TelemetryReading::class)->latestOfMany(['received_at', 'id']);
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class);
    }

    public function activeAlerts(): HasMany
    {
        return $this->hasMany(Alert::class)->where('status', 'active');
    }

    public function diagnostics(): HasMany
    {
        return $this->hasMany(DeviceDiagnostic::class);
    }

    public function connectionEvents(): HasMany
    {
        return $this->hasMany(DeviceConnectionEvent::class);
    }

    /**
     * Generate a cryptographically random revocable device token.
     * Returns the plaintext token ONCE; only its SHA-256 hash is stored.
     */
    public function issueNewToken(): string
    {
        $prefix = (string) config('smart_garden.security.token_prefix', 'sg_');
        $plain = $prefix.bin2hex(random_bytes(24));

        $this->forceFill([
            'api_token_hash' => hash('sha256', $plain),
            'token_prefix' => Str::substr($plain, 0, 12),
            'token_revoked_at' => null,
        ])->save();

        return $plain;
    }

    public function revokeToken(): void
    {
        $this->forceFill([
            'api_token_hash' => null,
            'token_prefix' => null,
            'token_revoked_at' => now(),
        ])->save();
    }

    public static function findByPlaintextToken(string $plainToken): ?self
    {
        if ($plainToken === '' || strlen($plainToken) < 16) {
            return null;
        }

        $hash = hash('sha256', $plainToken);

        return self::query()
            ->where('api_token_hash', $hash)
            ->where('is_active', true)
            ->whereNull('token_revoked_at')
            ->first();
    }
}
