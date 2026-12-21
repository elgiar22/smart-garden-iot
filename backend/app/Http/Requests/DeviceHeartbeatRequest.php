<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DeviceHeartbeatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->get('device') !== null;
    }

    public function rules(): array
    {
        $minSleep = (int) config('smart_garden.sleep_bounds.min_sec', 15);
        $maxSleep = (int) config('smart_garden.sleep_bounds.max_sec', 86400);

        return [
            'state' => ['required', 'string', Rule::in(['online', 'sleeping'])],
            'sleep_mode' => ['nullable', 'string', Rule::in(['normal', 'warning', 'critical', 'offline_retry'])],
            'expected_sleep_sec' => ['nullable', 'integer', "min:{$minSleep}", "max:{$maxSleep}"],
            'wifi_rssi' => ['nullable', 'integer', 'between:-120,0'],
            'free_heap' => ['nullable', 'integer', 'min:0'],
            'buffered_count' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'firmware_version' => ['nullable', 'string', 'max:32'],
        ];
    }
}
