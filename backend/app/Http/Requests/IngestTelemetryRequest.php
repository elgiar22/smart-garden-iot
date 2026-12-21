<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IngestTelemetryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->get('device') !== null;
    }

    public static function telemetryItemRules(): array
    {
        $minSleep = (int) config('smart_garden.sleep_bounds.min_sec', 15);
        $maxSleep = (int) config('smart_garden.sleep_bounds.max_sec', 86400);

        return [
            'client_reading_id' => ['required', 'string', 'min:4', 'max:128'],
            'recorded_at' => ['nullable'],
            'is_buffered' => ['sometimes', 'boolean'],
            'temperature_c' => ['nullable', 'numeric', 'between:-40,125'],
            'humidity_pct' => ['nullable', 'numeric', 'between:0,100'],
            'soil_raw' => ['nullable', 'integer', 'between:0,4095'],
            'potentiometer_raw' => ['nullable', 'integer', 'between:0,4095'],
            'sensor_fault_flags' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'config_version_used' => ['nullable', 'integer', 'min:1'],
            'wifi_rssi' => ['nullable', 'integer', 'between:-120,0'],
            'sleep_sec_applied' => ['nullable', 'integer', "min:{$minSleep}", "max:{$maxSleep}"],
            'entering_sleep' => ['sometimes', 'boolean'],
            'firmware_version' => ['nullable', 'string', 'max:32'],
            'firmware_health_score' => ['nullable', 'integer', 'between:0,100'],
            'notified_channels' => ['sometimes', 'array', 'max:5'],
            'notified_channels.*' => ['string', Rule::in(['smtp', 'email', 'telegram', 'ntfy'])],
        ];
    }

    public function rules(): array
    {
        return self::telemetryItemRules();
    }
}
